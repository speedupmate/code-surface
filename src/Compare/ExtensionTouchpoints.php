<?php

declare(strict_types=1);

namespace CodeSurface\Compare;

use CodeSurface\Check\CheckService;
use CodeSurface\Runtime\RuntimeConfig;

/**
 * Which of an extension's Magento core touchpoints differ between two releases: a core-only check
 * of the extension with the core range set to the two releases (any distribution), in the check report's finding
 * format. Reports are written as for any check (checks/<extension>/magento/<package>/<from>..<to>/).
 */
final class ExtensionTouchpoints
{
    /**
     * @return array{ran: bool, reason: ?string, warm: ?string, packages: list<array{package: string, findings: int, by_severity: array<string, int>, report: string, items: list<array<string, mixed>>}>, findings: int}
     */
    public static function of(RuntimeConfig $rc, ?string $appRoot, string $store, string $checks, string $extension, string $from, string $to, bool $build): array
    {
        $service = new CheckService($rc, $appRoot, $store, $checks, null, null, $build);
        $results = $service->run($extension, null, null, null, true, $from, $to, false, true);
        $packages = [];
        $total = 0;
        foreach ($results as $r) {
            if (!\CodeSurface\Core\CorePackages::isCore($r['range']->package)) {
                continue;
            }
            $items = array_map(static fn (array $f): array => [
                'file' => $f['usage']['file'], 'line' => $f['usage']['line'], 'how' => $f['usage']['how'], 'key' => $f['item']['key'],
                'change' => $f['change'], 'severity' => $f['severity'], 'rules' => $f['rules'],
            ], (array) $r['report']['findings']);
            $total += count($items);
            $packages[] = ['package' => $r['range']->package, 'findings' => count($items), 'by_severity' => (array) $r['report']['counts']['by_severity'], 'report' => $r['dir'] . '/check.md', 'items' => $items];
        }
        usort($packages, static fn (array $a, array $b): int => $b['findings'] <=> $a['findings'] ?: strcmp($a['package'], $b['package']));
        return ['ran' => (bool) $service->coreStatus['ran'], 'reason' => $service->coreStatus['ran'] ? null : (string) $service->coreStatus['reason'],
            'warm' => isset($service->coreStatus['warm']) ? (string) $service->coreStatus['warm'] : null, 'packages' => $packages, 'findings' => $total];
    }
}
