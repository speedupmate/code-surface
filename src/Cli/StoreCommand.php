<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Store\StorePrune;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'store', description: 'The snapshot store: `store prune` lists the generations with their sizes (dry run); --apply --confirm=<instance> deletes generations older than the current one')]
final class StoreCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'prune');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Delete (default: dry run, nothing is deleted)');
        $this->addOption('confirm', null, InputOption::VALUE_REQUIRED, 'With --apply: this instance\'s name (its hostname), so a command copied from another instance deletes nothing');
        $this->addOption('shared-duplicates', null, InputOption::VALUE_NONE, 'Instead of old generations: local files the surfaces repos or the shared core store hold with the same sha256');
        $this->addOption('generation', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these older generations (number, e.g. 5 for b5); default: every older one');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('action') !== 'prune') {
            throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use prune');
        }
        $rc = RuntimeConfig::fromInput($input);
        $root = $rc->storePath() ?? throw new \RuntimeException('No store folder: see `doctor`');
        $instance = self::instance();
        $only = $input->getOption('generation') === [] ? null : array_map(static fn (string $g): int => (int) ltrim($g, 'b'), $input->getOption('generation'));
        $prune = new StorePrune($root, BuilderVersion::CURRENT);
        if ($input->getOption('shared-duplicates')) {
            return $this->sharedDuplicates($input, $output, $prune, $rc, $instance);
        }
        $plan = $prune->plan();
        $chosen = static fn (array $g): bool => $g['status'] === 'older' && ($only === null || in_array($g['generation'], $only, true));
        $output->writeln(sprintf('Store %s on %s (current generation b%d)', $root, $instance, BuilderVersion::CURRENT));
        $free = 0;
        foreach ($plan as $g) {
            $free += $chosen($g) ? $g['bytes'] : 0;
            $output->writeln(sprintf('  b%-3d %9s  %s', $g['generation'], self::mb($g['bytes']), match (true) {
                $chosen($g) => 'older: ' . ($input->getOption('apply') ? 'delete' : 'would delete'),
                $g['status'] === 'older' => 'older: kept (not chosen)',
                $g['status'] === 'current' => 'current: kept',
                $g['status'] === 'newer' => 'newer than this tool: kept',
                default => 'symbolic link: kept',
            }));
        }
        foreach ($only ?? [] as $n) {
            if (!in_array($n, array_column(array_filter($plan, static fn (array $g): bool => $g['status'] === 'older'), 'generation'), true)) {
                throw new \InvalidArgumentException("b$n is not an older generation in this store: only generations older than b" . BuilderVersion::CURRENT . ' can be pruned');
            }
        }
        $blockers = $free === 0 ? [] : $prune->blockers($only);
        $user = (string) (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '') : '');
        if ($blockers !== []) {
            $output->writeln(sprintf('<comment>%s cannot delete %d path(s) of these generations; a prune as %s would delete nothing:</comment>', $user, count($blockers), $user));
            foreach (array_slice($blockers, 0, 20) as $b) {
                $output->writeln(sprintf('  %s (%s:%s, mode %s; writable by %s)', $b['path'], $b['owner'], $b['group'], $b['mode'], $b['writable_by']));
            }
            if (count($blockers) > 20) {
                $output->writeln(sprintf('  … and %d more', count($blockers) - 20));
            }
            $output->writeln('Run the prune as a user that can write them, or fix the modes (the owner runs: chmod -R g+w <path>; see `doctor`).');
        }
        if (!$input->getOption('apply')) {
            $args = $only === null ? '' : implode('', array_map(static fn (int $n): string => " --generation=$n", $only));
            $output->writeln($free === 0 ? 'Nothing to prune.' : sprintf('Would free %s. Dry run: nothing deleted. To delete, run on this instance: store prune --apply --confirm=%s%s', self::mb($free), $instance, $args));
            return Command::SUCCESS;
        }
        if ($input->getOption('confirm') !== $instance) {
            $output->writeln(sprintf('<error>--apply needs --confirm=%s (this instance); got %s. Nothing deleted.</error>', $instance, var_export($input->getOption('confirm'), true)));
            return Command::FAILURE;
        }
        $log = ($rc->dataDir ?? dirname($root)) . '/prune.log';
        if ($blockers !== []) {
            $output->writeln('<error>Nothing deleted.</error>');
            return Command::FAILURE;
        }
        $deleted = $prune->apply($only, $log);
        $output->writeln(sprintf('Deleted %d generations, freed %s; logged in %s.', count($deleted), self::mb(array_sum(array_column($deleted, 'bytes'))), $log));
        return Command::SUCCESS;
    }

    private function sharedDuplicates(InputInterface $input, OutputInterface $output, StorePrune $prune, RuntimeConfig $rc, string $instance): int
    {
        $repo = \CodeSurface\App\DiffServiceFactory::surfaces($rc);
        $core = $rc->coreStore !== null && is_dir($rc->coreStore) ? $rc->coreStore : null;
        if ($core === null && $repo === null) {
            $output->writeln('No surfaces repo and no shared core store attached (settings surfaces_repo, core_store): nothing to compare.');
            return Command::SUCCESS;
        }
        $files = [];
        foreach ([...($repo === null ? [] : $prune->repoDuplicates($repo)), ...($core === null ? [] : $prune->sharedDuplicates($core))] as $f) {
            $files[$f['path']] = $f;
        }
        ksort($files, SORT_STRING);
        $files = array_values($files);
        $bytes = array_sum(array_column($files, 'bytes'));
        $where = implode(' and ', array_filter([$repo === null ? null : 'the surfaces repos (' . implode(', ', $repo->available()) . ')', $core === null ? null : "the shared core store $core"]));
        $output->writeln(sprintf('%d local files (%s) are also in %s with the same sha256.', count($files), self::mb($bytes), $where));
        if ($files === []) {
            return Command::SUCCESS;
        }
        if (!$input->getOption('apply')) {
            $output->writeln("Dry run: nothing deleted. To delete, run on this instance: store prune --shared-duplicates --apply --confirm=$instance");
            return Command::SUCCESS;
        }
        if ($input->getOption('confirm') !== $instance) {
            $output->writeln(sprintf('<error>--apply needs --confirm=%s (this instance); got %s. Nothing deleted.</error>', $instance, var_export($input->getOption('confirm'), true)));
            return Command::FAILURE;
        }
        $log = ($rc->dataDir ?? dirname((string) $rc->storePath())) . '/prune.log';
        $output->writeln(sprintf('Deleted %d files, freed %s; logged in %s.', count($files), self::mb($prune->removeDuplicates($files, $log, "the shared layers hold ($where)")), $log));
        return Command::SUCCESS;
    }

    /** This instance's name: the hostname (every instance has the same application root path). */
    public static function instance(): string
    {
        return (string) (getenv('CODE_SURFACE_INSTANCE') ?: gethostname());
    }

    private static function mb(int $bytes): string
    {
        return sprintf('%.1f MB', $bytes / 1048576);
    }
}
