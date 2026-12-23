<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\Source\CloneLocator;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'versions', description: 'List the versions (git tags) of a package from its local clone')]
final class VersionsCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('package', InputArgument::REQUIRED, 'Composer name, e.g. hyva-themes/magento2-theme-module');
        $this->addOption('clone', null, InputOption::VALUE_REQUIRED, 'Path of the clone (default: found by its composer.json in the folders of the setting `clones`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $appRoot = $rc->appRoot;
        $clone = AppContext::locator($rc, $appRoot)->locate((string) $input->getArgument('package'), $input->getOption('clone'));
        foreach ((new LocalCloneSource($appRoot))->tags($clone) as $tag) {
            $output->writeln($tag);
        }
        return Command::SUCCESS;
    }
}
