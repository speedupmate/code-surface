<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\CloneTagFetcher;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'clones', description: 'Package clones of this instance: `clones list` (newest tag, newer tags on the remote), or opt-in `clones fetch-tags` (tags only: no checkout, no branch change)')]
final class ClonesCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::OPTIONAL, 'list or fetch-tags', 'list');
        $this->addOption('package', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Only these packages (default: every configured package with a clone)');
        $this->addOption('offline', null, InputOption::VALUE_NONE, 'list: do not ask the remotes for newer tags');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        $locator = AppContext::locatorOrNull($rc, $rc->appRoot) ?? throw new \RuntimeException('No clone folders: see `doctor`');
        $packages = $input->getOption('package') ?: \CodeSurface\Package\KnownPackages::all();
        $action = (string) $input->getArgument('action');
        if (!in_array($action, ['list', 'fetch-tags'], true)) {
            throw new \InvalidArgumentException("Unknown action $action: use list or fetch-tags");
        }
        foreach ($packages as $package) {
            try {
                $clone = $locator->locate($package);
            } catch (\RuntimeException) {
                $output->writeln("$package: no clone");
                continue;
            }
            if ($action === 'fetch-tags') {
                $r = (new CloneTagFetcher())->fetch($clone);
                $output->writeln(sprintf('%s: %d new tags%s; newest %s', $package, count($r['new']), $r['new'] === [] ? '' : ' (' . implode(', ', $r['new']) . ')', $r['newest'] ?? 'none'));
                continue;
            }
            $s = DoctorCommand::cloneStatus($clone, !$input->getOption('offline'), $rc->dataDir);
            $output->writeln("$package: {$s['detail']}");
        }
        return Command::SUCCESS;
    }
}
