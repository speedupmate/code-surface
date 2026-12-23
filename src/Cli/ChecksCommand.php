<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Check\CheckList;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'checks', description: 'List the check reports of this instance with time and staleness (Compatibility panel)')]
final class ChecksCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('extension', null, InputOption::VALUE_REQUIRED, 'Only this extension (path relative to the application root)');
        $this->addOption('package', null, InputOption::VALUE_REQUIRED, 'Only this package');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        $store = $rc->storePath() ?? throw new \RuntimeException('No store: see `doctor`');
        $checks = $rc->checksPath() ?? throw new \RuntimeException('No reports folder: see `doctor`');
        $list = (new CheckList($checks, \CodeSurface\App\DiffServiceFactory::catalog($store, $rc)))
            ->list($input->getOption('extension'), $input->getOption('package'));
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return Command::SUCCESS;
        }
        foreach ($list as $c) {
            $s = $c['counts']['by_severity'];
            $output->writeln(sprintf('%s  %s %s..%s  %d findings (breaking %d, possibly-breaking %d)  %s%s',
                $c['extension']['path'], $c['package'], $c['from'], $c['to'], $c['counts']['findings'], $s['breaking'], $s['possibly-breaking'],
                $c['checked_at'], $c['stale'] ? "  STALE ({$c['stale_reason']})" : ''));
        }
        return Command::SUCCESS;
    }
}
