<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Build\BuildPipeline;
use CodeSurface\Build\BuilderVersion;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'build', description: 'Build the surface snapshot of one package version')]
final class BuildCommand extends Command
{
    public function __construct(private readonly ?ExtractorRegistry $registry = null)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('package', InputArgument::REQUIRED, 'Composer name, e.g. hyva-themes/magento2-theme-module');
        $this->addArgument('version', InputArgument::REQUIRED, 'Git tag, e.g. 3.0.2');
        $this->addOption('clone', null, InputOption::VALUE_REQUIRED, 'Path of the clone (default: found by its composer.json in the folders of the setting `clones`)');
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, 'Write to this folder instead of the store');
        $this->addOption('only', null, InputOption::VALUE_REQUIRED, 'Comma-separated extractor ids (requires --out)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, static function (): never {
                MaterialisedVersion::releaseAll();
                exit(130);
            });
        }
        $package = (string) $input->getArgument('package');
        $only = $input->getOption('only');
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $appRoot = $rc->appRoot;
        $clone = (new \CodeSurface\Source\SourceResolver(AppContext::locatorOrNull($rc, $appRoot), PackageConfig::load(), $appRoot, DiffServiceFactory::coreSource($rc), AppContext::sourcesRepos($rc), $rc->tempRoot, surfaces: DiffServiceFactory::surfaces($rc)))
            ->for($package, $input->getOption('clone'));

        $registry = $this->registry ?? DefaultExtractors::registry();
        if ($this->registry === null) {
            BuilderVersion::assertConsistent($registry->versions(), BuilderVersion::map());
        }
        $pipeline = new BuildPipeline(
            $registry,
            new LocalCloneSource($appRoot),
            new StoreLayout($rc->store()),
            PackageConfig::load(),
            BuilderVersion::CURRENT,
            $rc->dataDir,
        );
        [$version, $note] = \CodeSurface\Version\ShortVersion::isShort((string) $input->getArgument('version'))
            ? \CodeSurface\Version\ShortVersion::resolve((string) $input->getArgument('version'), $clone->tags())
            : [(string) $input->getArgument('version'), null];
        if ($note !== null) {
            $output->writeln($note);
        }
        $report = $pipeline->build(
            $package,
            $version,
            $clone,
            $input->getOption('out'),
            is_string($only) ? array_values(array_filter(array_map('trim', explode(',', $only)))) : null,
        );
        foreach ($report->counts as $kind => $count) {
            $diag = $report->diagnostics[$kind] ?? [];
            $output->writeln(sprintf('%-15s %6d%s', $kind, $count, $diag === [] ? '' : '  ' . json_encode($diag)));
        }
        $output->writeln($report->paths['json']);
        if ($report->paths['md'] !== null) {
            $output->writeln($report->paths['md']);
        }
        return Command::SUCCESS;
    }
}
