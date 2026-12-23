<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Build\BuilderVersion;
use CodeSurface\Diff\DiffService;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'diff', description: 'Diff two versions of a package in the current store generation')]
final class DiffCommand extends Command
{
    /** @var (callable(InputInterface, StoreCatalog): DiffService)|null */
    private $serviceFactory;

    public function __construct(?callable $serviceFactory = null)
    {
        parent::__construct();
        $this->serviceFactory = $serviceFactory;
    }

    protected function configure(): void
    {
        $this->addArgument('package', InputArgument::REQUIRED, 'Composer name');
        $this->addArgument('from', InputArgument::REQUIRED, 'From version (tag)');
        $this->addArgument('to', InputArgument::REQUIRED, 'To version (tag)');
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, 'Write diff.json and diff.md to this folder instead of the store');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
        $this->addOption('clone', null, InputOption::VALUE_REQUIRED, 'Path of the clone used to build missing endpoints');
        $this->addOption('compat', null, InputOption::VALUE_REQUIRED, 'Compat module version override for coverage');
        $this->addOption('shared-notes', null, InputOption::VALUE_NONE, 'Print the diff as Markdown, including documented-only entries of upgrade notes shared with other packages (builds the diff first if missing)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $catalog = DiffServiceFactory::catalog($rc->store(), $rc);
        $service = $this->serviceFactory !== null
            ? ($this->serviceFactory)($input, $catalog)
            : DiffServiceFactory::fromOptions($rc->appRoot, $rc->store(), self::option($input, 'clone'), self::option($input, 'compat'), $catalog, $rc);
        [$package, $from, $to] = [(string) $input->getArgument('package'), (string) $input->getArgument('from'), (string) $input->getArgument('to')];
        foreach ([&$from, &$to] as &$v) {
            if (\CodeSurface\Version\ShortVersion::isShort($v)) {
                $appRoot = $rc->appRoot;
                $tags = (new \CodeSurface\Source\SourceResolver(AppContext::locatorOrNull($rc, $appRoot), \CodeSurface\Package\PackageConfig::load(), $appRoot, DiffServiceFactory::coreSource($rc), AppContext::sourcesRepos($rc), $rc->tempRoot, surfaces: DiffServiceFactory::surfaces($rc)))
                    ->for($package, $input->hasOption('clone') ? $input->getOption('clone') : null)->tags();
                [$v, $note] = \CodeSurface\Version\ShortVersion::resolve($v, $tags);
                $output->writeln((string) $note);
            }
        }
        unset($v);
        if ($input->getOption('shared-notes')) {
            $file = ($input->getOption('out') ?? $catalog->diffDir($package, $from, $to)) . '/diff.json';
            if (!is_file($file)) {
                $service->diff($package, $from, $to, $input->getOption('out'));
            }
            $output->write((new \CodeSurface\Diff\DiffMarkdownRenderer())->render(json_decode((string) file_get_contents($file), false, 512, JSON_THROW_ON_ERROR), true), false, OutputInterface::OUTPUT_RAW);
            return Command::SUCCESS;
        }
        $paths = $service->diff($package, $from, $to, $input->getOption('out'));
        $counts = json_decode((string) file_get_contents($paths['json']), true)['counts'];
        $output->writeln(sprintf('added %d, changed %d, removed %d (breaking %d, possibly-breaking %d, additive %d)',
            $counts['added'], $counts['changed'], $counts['removed'], $counts['by_severity']['breaking'], $counts['by_severity']['possibly-breaking'], $counts['by_severity']['additive']));
        $output->writeln($paths['json']);
        $output->writeln($paths['md']);
        return Command::SUCCESS;
    }

    private static function option(InputInterface $input, string $name): ?string
    {
        return $input->hasOption($name) && is_string($input->getOption($name)) ? $input->getOption($name) : null;
    }
}
