<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Check\CheckService;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'check', description: 'Check an extension or theme folder against the changes of the packages it requires or builds on')]
final class CheckCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('extension', InputArgument::REQUIRED, 'Extension folder (with composer.json) or theme folder');
        $this->addOption('package', null, InputOption::VALUE_REQUIRED, 'Only this package');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'From version (overrides composer.json)');
        $this->addOption('to', null, InputOption::VALUE_REQUIRED, 'To version (overrides composer.json)');
        $this->addOption('range', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Versions of one package, as <package>:<from>..<to>; repeat it for more packages. Also for packages composer.json does not require');
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, 'Report folder (default: <data folder>/checks, see `doctor`)');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root (default: <data folder>/store, see `doctor`)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
        $this->addOption('compat', null, InputOption::VALUE_REQUIRED, 'Compat module version override');
        $this->addOption('core', null, InputOption::VALUE_NEGATABLE, 'Also check the Magento core packages the extension uses, from the magento-sources repo (on by default; --no-core to skip)');
        $this->addOption('core-from', null, InputOption::VALUE_REQUIRED, 'Core range start (default: the installed Magento release)');
        $this->addOption('core-to', null, InputOption::VALUE_REQUIRED, 'Core range end (default: newest release of the same line, security releases included)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = \CodeSurface\Runtime\RuntimeConfig::fromInput($input);
        $service = new CheckService($rc, $rc->appRoot, $rc->store(), (string) ($input->getOption('out') ?? $rc->checks()), $input->getOption('compat'));
        $results = $service->run((string) $input->getArgument('extension'), $input->getOption('package'), $input->getOption('from'), $input->getOption('to'), $input->getOption('core') !== false, $input->getOption('core-from'), $input->getOption('core-to'),
            $input->getOption('core') === null && $input->getOption('core-from') === null && $input->getOption('core-to') === null, false, \CodeSurface\Check\RangeResolver::parse($input->getOption('range')));
        $status = $service->coreStatus;
        $output->writeln($status['ran'] ? "Magento core {$status['range']} (" . ($status['direction'] ?? 'override') . "): checked (--no-core to skip)" : "Magento core: not checked: {$status['reason']}");
        if (($status['commerce_skipped'] ?? []) !== []) {
            $output->writeln('Adobe Commerce: core checks cover open-source packages only; not checked: ' . implode(', ', $status['commerce_skipped']));
        }
        foreach ($service->skipped as $p => $why) {
            $output->writeln("$p $why");
        }
        foreach ($service->busy as $p => $why) {
            $output->writeln("$p skipped: $why");
        }
        foreach ($service->coreSkipped as $p => $why) {
            $output->writeln("core $p skipped: $why");
        }
        foreach ($service->newer as $why) {
            $output->writeln("$why (--to)");
        }
        if ($results === []) {
            $output->writeln('Nothing to check: it requires or builds on no package version range the tool has snapshots for.');
        }
        foreach ($results as $r) {
            $c = $r['report']['counts'];
            $output->writeln(sprintf('%s %s..%s: %d findings (breaking %d, possibly-breaking %d)%s%s%s — %s/check.md', $r['range']->package, $r['range']->from, $r['range']->to, $c['findings'], $c['by_severity']['breaking'], $c['by_severity']['possibly-breaking'], isset($c['extension_findings']) ? ", {$c['extension_findings']} in the extension itself" : '', isset($c['code_to_read']) ? ", {$c['code_to_read']} changed functions to read" : '', isset($c['deprecated_uses']) ? ", {$c['deprecated_uses']} deprecated items used" : '', $r['dir']));
        }
        return 0;
    }
}
