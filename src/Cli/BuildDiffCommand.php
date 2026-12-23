<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Build\BuilderVersion;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Internal: builds one diff (or, without <to>, one snapshot) into a store unless it exists; parallel
 * core builds and `core-store build` run it per package. With --shared-build the build ignores this instance: no
 * installed release (no vendor/ verification), no instance or shared store, only --store; other packages come from the
 * sources repos only (no clone, no public URL), so the snapshot names the same source on every instance.
 */
#[AsCommand(name: 'build-diff', description: 'Internal: build one diff (or one snapshot) into the store unless it exists', hidden: true)]
final class BuildDiffCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('package', InputArgument::REQUIRED);
        $this->addArgument('from', InputArgument::REQUIRED);
        $this->addArgument('to', InputArgument::OPTIONAL, 'Without it: only the snapshot of <from>');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root');
        $this->addOption('shared-build', null, InputOption::VALUE_NONE, 'For the shared core store: independent of this instance');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $shared = (bool) $input->getOption('shared-build');
        $catalog = $shared ? new StoreCatalog(new StoreLayout($rc->store()), BuilderVersion::CURRENT) : DiffServiceFactory::catalog($rc->store(), $rc);
        $core = $shared ? static fn (): \CodeSurface\Core\CoreSource => \CodeSurface\Core\CoreSources::forRuntime($rc, false) : null;
        $service = DiffServiceFactory::fromOptions($rc->appRoot, $rc->store(), null, null, $catalog, $rc, $core, $shared);
        $package = (string) $input->getArgument('package');
        $to = $input->getArgument('to');
        if (is_string($to) && $to !== '') {
            $service->ensure($package, (string) $input->getArgument('from'), $to);
        } else {
            $service->ensureSnapshot($package, (string) $input->getArgument('from'));
        }
        $output->writeln(sprintf('peak %d MB', intdiv(memory_get_peak_usage(true), 1048576)));
        return Command::SUCCESS;
    }
}
