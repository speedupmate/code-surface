<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Build\BuilderVersion;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Store\SurfacesRepo;
use CodeSurface\Store\WantedBranches;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The instance side of the shared repos.
 *
 * - `repos wanted`: one `<repo> <branch>` line per branch this instance wants (repo: magento-sources,
 *   magento-sources-private, magento-surfaces, hyva-surfaces-private), nothing else on stdout, exit 0 also for
 *   an empty list. The attach step on the host fetches each line into the instance's copy (see attach-steps.md).
 * - `repos clean-cache`: after a fetch, removes surfaces-cache folders of commits no branch points at any more.
 */
#[AsCommand(name: 'repos', description: 'The shared repos: `repos wanted` prints "<repo> <branch>" lines for the attach step; `repos clean-cache` removes cache folders of old branch commits')]
final class ReposCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'wanted or clean-cache');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'wanted: a JSON list of {repo, branch, copy, host, present}');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        return match ($input->getArgument('action')) {
            'wanted' => $this->wanted($input, $output, $rc),
            'clean-cache' => $this->cleanCache($output, $rc),
            default => throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use wanted or clean-cache'),
        };
    }

    private function wanted(InputInterface $input, OutputInterface $output, RuntimeConfig $rc): int
    {
        $lines = WantedBranches::compute($rc);
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode(array_map(static fn (array $l): array => $l + [
                'copy' => WantedBranches::copyOf($l['repo'], $rc),
                'host' => WantedBranches::hostPath($l['repo'], $rc),
                'present' => self::present(WantedBranches::copyOf($l['repo'], $rc), $l['branch']),
            ], $lines), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return Command::SUCCESS;
        }
        foreach ($lines as $l) {
            $output->writeln("{$l['repo']} {$l['branch']}", OutputInterface::OUTPUT_RAW);
        }
        return Command::SUCCESS;
    }

    private function cleanCache(OutputInterface $output, RuntimeConfig $rc): int
    {
        $root = DiffServiceFactory::surfacesCache($rc);
        $removed = SurfacesRepo::cleanCache($root, BuilderVersion::CURRENT, DiffServiceFactory::surfaces($rc));
        foreach ($removed as $r) {
            $output->writeln(sprintf('removed %s (%d bytes)', $r['path'], $r['bytes']));
        }
        $output->writeln(sprintf('%s: %d removed, %d bytes freed', $root, count($removed), array_sum(array_column($removed, 'bytes'))));
        return Command::SUCCESS;
    }

    /** Whether the copy has the branch. */
    public static function present(string $copy, string $branch): bool
    {
        return is_dir($copy) && (new \CodeSurface\Source\GitReader($copy))->tryRun('rev-parse', '--verify', '--quiet', "refs/heads/$branch^{commit}") !== null;
    }
}
