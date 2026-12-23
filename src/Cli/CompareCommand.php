<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Compare\ExtensionTouchpoints;
use CodeSurface\Compare\ReleaseCompare;
use CodeSurface\Runtime\RuntimeConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `compare <from> <to>`: two Magento or Mage-OS releases (2.4.9, mageos-4.2.0, short forms
 * 2.4 / mageos-4.2), package by package in the core diff format; `--package` for one package's items, `--extension`
 * for which of an extension's core touchpoints differ, `--map` for the Mage-OS ↔ Magento map. Builds missing
 * snapshots (CLI only).
 */
#[AsCommand(name: 'compare', description: 'Compare two releases of Magento or Mage-OS (e.g. compare 2.4.9 mageos-4.2.0): which core packages differ, one package\'s changes (--package), or which of an extension\'s core touchpoints differ (--extension)')]
final class CompareCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('from', InputArgument::REQUIRED, 'A release: 2.4.9, 2.4.8-p5, mageos-4.2.0 (or short: 2.4, mageos-4.2)');
        $this->addArgument('to', InputArgument::REQUIRED, 'A release');
        $this->addOption('package', null, InputOption::VALUE_REQUIRED, 'One store package (magento/module-quote, magento/framework.app): its changed items');
        $this->addOption('extension', null, InputOption::VALUE_REQUIRED, 'An extension folder: which of its Magento core touchpoints differ');
        $this->addOption('map', null, InputOption::VALUE_NONE, 'Also show the Mage-OS ↔ Magento package map and how the base release is known');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'JSON');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        $from = (string) $input->getArgument('from');
        $to = (string) $input->getArgument('to');
        $compare = new ReleaseCompare($rc, $rc->appRoot, $rc->store(), true);
        $ext = $input->getOption('extension');
        if (is_string($ext)) {
            $folder = realpath($ext) ?: throw new \InvalidArgumentException("Not an extension folder: $ext");
            $c = $compare->header($from, $to);
            $tp = ExtensionTouchpoints::of($rc, $rc->appRoot, $rc->store(), $rc->checks(), $folder, $c['from']['release'], $c['to']['release'], true);
            if ($input->getOption('json')) {
                $output->writeln((string) json_encode(['from' => $c['from'], 'to' => $c['to'], 'relation' => $c['relation'], 'touchpoints' => $tp], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                return Command::SUCCESS;
            }
            $this->header($output, $c);
            if (!$tp['ran']) {
                $output->writeln("Core touchpoints not compared: {$tp['reason']}");
                return Command::FAILURE;
            }
            $output->writeln(sprintf('Touchpoints of %s that differ between %s and %s: %d in %d of %d packages it uses', $ext, $c['from']['release'], $c['to']['release'], $tp['findings'],
                count(array_filter($tp['packages'], static fn (array $p): bool => $p['findings'] > 0)), count($tp['packages'])));
            foreach ($tp['packages'] as $p) {
                if ($p['findings'] === 0) {
                    continue;
                }
                $output->writeln(sprintf('  %s: %d (%s) — %s', $p['package'], $p['findings'], self::sev($p['by_severity']), $p['report']));
                foreach ($p['items'] as $i) {
                    $output->writeln(sprintf('    %s:%d %s %s — %s, %s', $i['file'], $i['line'], $i['how'], $i['key'], $i['change'], $i['severity']));
                }
            }
            return Command::SUCCESS;
        }
        $package = $input->getOption('package');
        $c = $compare->compare($from, $to, is_string($package) ? $package : null);
        if ($input->getOption('json')) {
            $out = $c;
            if ($input->getOption('map')) {
                $out['maps'] = self::maps($rc, $c);
            }
            $output->writeln((string) json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return $c['missing'] === [] ? Command::SUCCESS : Command::FAILURE;
        }
        $this->header($output, $c);
        if ($input->getOption('map')) {
            foreach (self::maps($rc, $c) as $release => $m) {
                $output->writeln(sprintf('Map of %s: %d magento/* names served by %s* packages%s; %d additions', $release, count($m['map']), (string) \CodeSurface\Core\Distributions::of((string) $release)?->vendor(), $m['name_rule'] ? ' (name rule: no replace data)' : ' (from replace)', count($m['additions'])));
            }
        }
        $tot = $c['totals'];
        $output->writeln(sprintf('%d packages in both: %d differ, %d the same; items: breaking %d, possibly-breaking %d, additive %d', $tot['packages'], $tot['differ'], $tot['same'], $tot['breaking'], $tot['possibly-breaking'], $tot['additive']));
        foreach (['only_from' => "Only in {$c['from']['release']}", 'only_to' => "Only in {$c['to']['release']}"] as $k => $label) {
            if ($c[$k] !== []) {
                $output->writeln(sprintf('%s (%d): %s', $label, count($c[$k]), implode(', ', $c[$k])));
            }
        }
        foreach ($c['additions'] as $release => $list) {
            $output->writeln(sprintf('%s additions in %s (no Magento counterpart, not compared) (%d): %s', (string) \CodeSurface\Core\Distributions::of((string) $release)?->label(), $release, count($list), implode(', ', $list)));
        }
        if ($c['unavailable'] !== []) {
            $output->writeln(sprintf('Not compared, their licence keeps them out of the shared data (%d; needs the sources repos): %s', count($c['unavailable']), implode(', ', array_keys($c['unavailable']))));
        }
        if ($c['missing'] !== []) {
            $output->writeln(sprintf('<error>%d package(s) could not be compared (no snapshot): %s</error>', count($c['missing']), implode(', ', array_slice($c['missing'], 0, 10))));
        }
        foreach ($c['packages'] as $row) {
            if ($row['items'] === 0) {
                continue;
            }
            $output->writeln(sprintf('  %-60s %4d items (%s)  %s', $row['package'], $row['items'], self::sev($row['by_severity']), $row['diff']));
            foreach (isset($row['document']) ? $row['document']['items'] : [] as $i) {
                $output->writeln(sprintf('    %-17s %-8s %s  [%s]', $i['severity'], $i['change'], $i['key'], implode(', ', $i['rules'])));
            }
        }
        return $c['missing'] === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /** @param array<string, mixed> $c */
    private function header(OutputInterface $output, array $c): void
    {
        $side = static fn (array $s): string => $s['release'] . ' (' . (($d = \CodeSurface\Core\Distributions::byId($s['distribution'])) !== null ? $d->label() . ', based on Magento ' . ($s['based_on'] ?? 'unknown') : 'Magento') . ')';
        $output->writeln($side($c['from']) . ' → ' . $side($c['to']));
        foreach ($c['relation'] as $line) {
            $output->writeln($line);
        }
    }

    /** @param array<string, int> $sev */
    private static function sev(array $sev): string
    {
        return sprintf('breaking %d, possibly-breaking %d, additive %d', $sev['breaking'] ?? 0, $sev['possibly-breaking'] ?? 0, $sev['additive'] ?? 0);
    }

    /** @param array<string, mixed> $c @return array<string, array<string, mixed>> */
    public static function maps(RuntimeConfig $rc, array $c): array
    {
        $repo = \CodeSurface\Core\CoreSources::forRuntime($rc, false, false);
        $out = [];
        foreach ([$c['from']['release'], $c['to']['release']] as $r) {
            if (($m = $repo->distributionMap($r)) !== null) {
                $out[$r] = $m->toArray();
            }
        }
        return $out;
    }
}
