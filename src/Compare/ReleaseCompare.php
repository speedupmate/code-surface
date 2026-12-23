<?php

declare(strict_types=1);

namespace CodeSurface\Compare;

use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreSources;
use CodeSurface\Core\CorePackages;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Support\Paths;
use CodeSurface\Support\PhpWorker;
use Symfony\Component\Process\Process;

/**
 * Two releases of any distribution, package by package: "is this different in Mage-OS than in
 * Magento?". Packages are the store packages of both releases under their magento/* names (Core\DistributionMap for
 * Mage-OS); each pair is a diff in the core-check format, read from the instance store or the surfaces repos, else
 * computed from the two snapshots. Snapshots are built only when building is allowed (CLI); MCP never builds core and
 * names the command instead. Packages on one side only are listed, not diffed.
 */
final class ReleaseCompare
{
    private CoreSources $repo;
    private StoreCatalog $catalog;

    public function __construct(private readonly RuntimeConfig $rc, private readonly ?string $appRoot, private readonly string $store, private readonly bool $build, ?StoreCatalog $catalog = null)
    {
        $this->repo = CoreSources::forRuntime($rc, false, false);
        if ($this->repo->productVersions() === []) {
            throw new \RuntimeException("No Magento releases known: {$rc->surfacesRepo} and {$rc->coreRepo} are missing or hold none. Clone magento-surfaces (README, Get started).");
        }
        $this->catalog = $catalog ?? DiffServiceFactory::catalog($store, $rc);
    }

    /**
     * @return array{from: array<string, mixed>, to: array<string, mixed>, relation: list<string>, packages: list<array<string, mixed>>, only_from: list<string>, only_to: list<string>,
     *     additions: array<string, list<string>>, missing: list<string>, unavailable: array<string, string>, command: ?string, totals: array<string, int>}
     */
    public function compare(string $from, string $to, ?string $package = null): array
    {
        $resolver = new CoreRangeResolver($this->repo, null);
        $f = $resolver->releaseOf($from, 'from');
        $t = $resolver->releaseOf($to, 'to');
        $pf = $this->repo->storePackages($f);
        $pt = $this->repo->storePackages($t);
        $both = array_values(array_intersect($pf, $pt));
        if ($package !== null) {
            if (!in_array($package, $both, true)) {
                throw new \InvalidArgumentException("$package is not a store package of both $f and $t" . (in_array($package, $pf, true) || in_array($package, $pt, true) ? ' (only in ' . (in_array($package, $pf, true) ? $f : $t) . ')' : ''));
            }
            $both = [$package];
        }
        // left out of the surfaces repos for their licence, and no sources repo to build them from: named, not compared
        $unavailable = [];
        foreach ($both as $p) {
            $why = $this->repo->unavailable($f, $p) ?? $this->repo->unavailable($t, $p);
            if ($why !== null && $this->diffFile($p, $f, $t) === null) {
                $unavailable[$p] = $why;
            }
        }
        $both = array_values(array_diff($both, array_keys($unavailable)));
        if ($this->build) {
            $this->buildMissing($both, $f, $t);
        }
        $rows = $missing = [];
        $totals = ['packages' => count($both), 'differ' => 0, 'same' => 0, 'breaking' => 0, 'possibly-breaking' => 0, 'additive' => 0];
        foreach ($both as $p) {
            $file = $this->diffFile($p, $f, $t);
            if ($file === null) {
                $missing[] = $p;
                continue;
            }
            $d = json_decode((string) file_get_contents($file), true);
            $sev = (array) ($d['counts']['by_severity'] ?? []);
            $n = count((array) $d['items']);
            $totals[$n === 0 ? 'same' : 'differ']++;
            foreach (['breaking', 'possibly-breaking', 'additive'] as $k) {
                $totals[$k] += (int) ($sev[$k] ?? 0);
            }
            $rows[] = ['package' => $p, 'items' => $n, 'by_severity' => $sev, 'diff' => $file] + ($package !== null ? ['document' => $d] : []);
        }
        usort($rows, static fn (array $a, array $b): int => $b['items'] <=> $a['items'] ?: strcmp($a['package'], $b['package']));
        $mapF = $this->repo->distributionMap($f);
        $mapT = $this->repo->distributionMap($t);
        return [
            'from' => self::side($f, $mapF),
            'to' => self::side($t, $mapT),
            'relation' => array_values(array_filter([$mapF?->describe(), $mapT?->describe()])),
            'packages' => $rows,
            'only_from' => $package === null ? array_values(array_diff($pf, $pt)) : [],
            'only_to' => $package === null ? array_values(array_diff($pt, $pf)) : [],
            'additions' => array_filter([$f => $mapF === null ? [] : $mapF->additions, $t => $mapT === null ? [] : $mapT->additions]),
            'missing' => $missing,
            'unavailable' => $unavailable,
            'command' => $missing === [] ? null : "bin/code-surface compare $f $t" . ($package !== null ? " --package=$package" : '') . ' (CLI: builds the missing snapshots)',
            'totals' => $totals,
        ];
    }

    /** @return array{from: array<string, mixed>, to: array<string, mixed>, relation: list<string>} the two releases resolved, without any diff */
    public function header(string $from, string $to): array
    {
        $resolver = new CoreRangeResolver($this->repo, null);
        $f = $resolver->releaseOf($from, 'from');
        $t = $resolver->releaseOf($to, 'to');
        $mapF = $this->repo->distributionMap($f);
        $mapT = $this->repo->distributionMap($t);
        return ['from' => self::side($f, $mapF), 'to' => self::side($t, $mapT), 'relation' => array_values(array_filter([$mapF?->describe(), $mapT?->describe()]))];
    }

    /** @return array<string, mixed> */
    public static function side(string $release, ?\CodeSurface\Core\DistributionMap $map): array
    {
        return ['release' => $release, 'distribution' => \CodeSurface\Core\Distributions::idOf($release)] + ($map === null ? [] : ['based_on' => $map->baseRelease, 'based_on_from' => $map->baseFrom]);
    }

    /** The diff file: the store or the surfaces repos, else computed from the two snapshots when both are there; null otherwise. */
    private function diffFile(string $package, string $f, string $t): ?string
    {
        $file = $this->catalog->diffDir($package, $f, $t) . '/diff.json';
        if (is_file($file)) {
            return $file;
        }
        if (!$this->catalog->has($package, $f) || !$this->catalog->has($package, $t)) {
            return null;
        }
        DiffServiceFactory::fromOptions($this->appRoot, $this->store, null, null, $this->catalog, $this->rc)->ensure($package, $f, $t);
        return is_file($file) ? $file : null;
    }

    /**
     * CLI: the snapshots neither the store nor the surfaces repos have, built in parallel (build-diff children: they
     * read the same layers and write the instance store).
     *
     * @param list<string> $packages
     */
    private function buildMissing(array $packages, string $f, string $t): void
    {
        $queue = [];
        foreach ($packages as $p) {
            if (!is_file($this->catalog->diffDir($p, $f, $t) . '/diff.json') && (!$this->catalog->has($p, $f) || !$this->catalog->has($p, $t))) {
                $queue[] = $p;
            }
        }
        usort($queue, static fn (string $a, string $b): int => (int) CorePackages::isPart($b) <=> (int) CorePackages::isPart($a) ?: strcmp($a, $b));
        $bin = Paths::toolRoot() . '/bin/code-surface';
        $running = [];
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < max(1, $this->rc->buildJobs)) {
                $p = array_shift($queue);
                $proc = new Process(PhpWorker::command([$bin, 'build-diff', $p, $f, $t, '--store=' . $this->store, ...($this->appRoot !== null ? ['--app-root=' . $this->appRoot] : [])]));
                $proc->setTimeout(null);
                $proc->start();
                $running[] = $proc;
            }
            usleep(50000);
            $running = array_values(array_filter($running, static fn (Process $p): bool => $p->isRunning()));
        }
    }
}
