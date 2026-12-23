<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Build\BuilderVersion;
use CodeSurface\Diff\ChainPlanner;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'diff-chain', description: 'Diff one release line, pre-release series, or the configured cross-line pairs of a package')]
final class DiffChainCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('package', InputArgument::REQUIRED, 'Composer name');
        $this->addArgument('line', InputArgument::OPTIONAL, '`pairs`, a stable line such as 3.0, or a pre-release series such as 1.4.0-beta; omit to list the lines');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
        $this->addOption('clone', null, InputOption::VALUE_REQUIRED, 'Path of the clone');
        $this->addOption('compat', null, InputOption::VALUE_REQUIRED, 'Compat module version override for coverage');
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only list the planned pairs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $package = (string) $input->getArgument('package');
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $appRoot = $rc->appRoot;
        $source = (new SourceResolver(AppContext::locatorOrNull($rc, $appRoot), PackageConfig::load(), $appRoot, DiffServiceFactory::coreSource($rc), AppContext::sourcesRepos($rc), $rc->tempRoot, surfaces: DiffServiceFactory::surfaces($rc)))->for($package, $input->getOption('clone'));
        $tags = $source->tags();
        $line = $input->getArgument('line');
        if ($line === null) {
            $output->writeln(implode("\n", [...ChainPlanner::lines($tags), 'pairs']));
            return Command::SUCCESS;
        }
        $catalog = DiffServiceFactory::catalog($rc->store(), $rc);
        $pairs = ChainPlanner::load()->plan($package, $tags, (string) $line);
        if ($pairs === []) {
            $output->writeln("No pairs for $package $line");
            return Command::FAILURE;
        }
        $service = null;
        foreach ($pairs as [$from, $to]) {
            if (is_file($catalog->diffDir($package, $from, $to) . '/diff.json')) {
                $output->writeln("exists  $from..$to");
                continue;
            }
            if ($input->getOption('dry-run')) {
                $output->writeln("planned $from..$to");
                continue;
            }
            $service ??= DiffServiceFactory::fromOptions($rc->appRoot, $rc->store(), self::option($input, 'clone'), self::option($input, 'compat'), $catalog, $rc);
            $service->ensure($package, $from, $to);
            $output->writeln("diffed  $from..$to");
        }
        return Command::SUCCESS;
    }

    private static function option(InputInterface $input, string $name): ?string
    {
        return $input->hasOption($name) && is_string($input->getOption($name)) ? $input->getOption($name) : null;
    }
}
