<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Check\CheckService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Builds everything a default check of an extension needs: Hyvä and Magewire snapshots and diffs, the Magento
 * core packages of the default (or given) core range and the ones chains add. MCP calls never build core; run this
 * after a rollout (the attach script does, as magento) or when an extension is added. It is a full check, so it also
 * writes the reports.
 */
#[AsCommand(name: 'warm', description: 'Build the snapshots and diffs a default check of an extension needs, Magento core included, so MCP calls answer from the store')]
final class WarmCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('extension', InputArgument::REQUIRED, 'Extension folder (with composer.json) or theme folder');
        $this->addOption('core-from', null, InputOption::VALUE_REQUIRED, 'Core range start (default: as a check: forward or backward from the installed release)');
        $this->addOption('core-to', null, InputOption::VALUE_REQUIRED, 'Core range end');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $store = $rc->store();
        $gen = rtrim($store, '/') . '/b' . BuilderVersion::CURRENT;
        $before = self::diffCount($gen);
        $start = microtime(true);
        $service = new CheckService($rc, $rc->appRoot, $store, $rc->checks());
        $from = $input->getOption('core-from');
        $to = $input->getOption('core-to');
        $results = $service->run((string) $input->getArgument('extension'), null, null, null, true, $from, $to, $from === null && $to === null);
        $status = $service->coreStatus;
        foreach ($service->busy as $p => $why) {
            $output->writeln("$p skipped: $why");
        }
        foreach ($service->coreSkipped as $p => $why) {
            $output->writeln("core $p skipped: $why");
        }
        $core = array_filter($results, static fn (array $r): bool => \CodeSurface\Core\CorePackages::isCore($r['range']->package));
        $output->writeln(sprintf('Warmed in %.1f s: %d packages ready (%d Magento core, %d of them added for chains), %d diffs built now. %s Reports written as by `check`.',
            microtime(true) - $start, count($results), count($core), count($service->addedForChains), self::diffCount($gen) - $before,
            $status['ran'] ? "Magento core {$status['range']} ({$status['direction']})." : "Magento core not built: {$status['reason']}."));
        return $service->busy === [] ? Command::SUCCESS : Command::FAILURE;
    }

    private static function diffCount(string $gen): int
    {
        return count(glob($gen . '/*/*/diffs/*/diff.json') ?: []);
    }
}
