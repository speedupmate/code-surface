<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Version\VersionOrder;

/**
 * Snapshots and diffs present in one store generation, read from the instance store, then the
 * instance's copies of the surfaces repos (any package; core diffs), then, for Magento core
 * packages, a shared read-only core store folder of the same generation. A path resolves to the
 * first layer that has the file, else to the instance store (where a build writes). Instances never write into the
 * shared layers.
 */
final class StoreCatalog
{
    /** @param ?string $shared root of a shared core store (with `b<N>/` inside); ignored when it lacks this generation */
    public function __construct(private readonly StoreLayout $layout, private readonly int $generation, private readonly ?string $shared = null, private readonly ?SurfacesRepo $surfaces = null)
    {
    }

    public function snapshotPath(string $package, string $version): string
    {
        $local = $this->layout->versionDir($this->generation, $package, $version) . '/surface.json';
        if (is_file($local)) {
            return $local;
        }
        if ($this->surfaces !== null && ($r = $this->surfaces->path("$package/$version/surface.json")) !== null) {
            return $r;
        }
        $shared = $this->sharedRoot($package);
        if ($shared !== null && is_file($s = "$shared/$package/$version/surface.json")) {
            return $s;
        }
        return $local;
    }

    /**
     * Where a snapshot comes from: `instance` (built here), `surfaces` (with repo, branch, commit), `core-store` (the
     * shared folder), or `missing` (built here on first use).
     *
     * @return array{layer: string, repo?: string, branch?: string, commit?: string}
     */
    public function origin(string $package, string $version): array
    {
        if (is_file($this->layout->versionDir($this->generation, $package, $version) . '/surface.json')) {
            return ['layer' => 'instance'];
        }
        if ($this->surfaces !== null && ($o = $this->surfaces->origin("$package/$version/surface.json")) !== null) {
            return ['layer' => 'surfaces', 'repo' => $o['repo'], 'branch' => $o['branch'], 'commit' => $o['commit']];
        }
        $shared = $this->sharedRoot($package);
        return ['layer' => $shared !== null && is_file("$shared/$package/$version/surface.json") ? 'core-store' : 'missing'];
    }

    public function surfaces(): ?SurfacesRepo
    {
        return $this->surfaces;
    }

    public function has(string $package, string $version): bool
    {
        return is_file($this->snapshotPath($package, $version));
    }

    /** Whether the snapshot is read from a shared layer (surfaces repo or core store folder), not built here. */
    public function isShared(string $package, string $version): bool
    {
        return in_array($this->origin($package, $version)['layer'], ['surfaces', 'core-store'], true);
    }

    /** @return list<string> version-sorted */
    public function versions(string $package): array
    {
        if (!StoreLayout::isPackage($package)) {
            return [];
        }
        $out = [];
        foreach ([$this->generationRoot() . '/' . $package, ($this->sharedRoot($package) ?? '/nonexistent') . '/' . $package] as $dir) {
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $v) {
                if ($v !== '.' && $v !== '..' && $v !== 'diffs' && is_file("$dir/$v/surface.json")) {
                    $out[$v] = true;
                }
            }
        }
        foreach ($this->repoSnapshots()[$package] ?? [] as $v) {
            $out[$v] = true;
        }
        return VersionOrder::sort(array_keys($out));
    }

    /** @return list<string> package names with at least one snapshot, sorted */
    public function packages(): array
    {
        $out = [];
        foreach (array_filter([$this->generationRoot(), $this->sharedGeneration()]) as $root) {
            foreach (is_dir($root) ? (scandir($root) ?: []) : [] as $vendor) {
                if ($vendor[0] === '.' || !is_dir("$root/$vendor")) {
                    continue;
                }
                foreach (scandir("$root/$vendor") ?: [] as $pkg) {
                    if ($pkg[0] !== '.' && $this->versions("$vendor/$pkg") !== []) {
                        $out["$vendor/$pkg"] = true;
                    }
                }
            }
        }
        foreach (array_keys($this->repoSnapshots()) as $p) {
            $out[$p] = true;
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);
        return $out;
    }

    public function diffDir(string $package, string $from, string $to): string
    {
        $local = $this->layout->diffDir($this->generation, $package, $from, $to);
        if (is_file("$local/diff.json")) {
            return $local;
        }
        if ($this->surfaces !== null && ($r = $this->surfaces->path("$package/diffs/$from..$to/diff.json")) !== null) {
            return dirname($r);
        }
        $shared = $this->sharedRoot($package);
        if ($shared !== null && is_file("$shared/$package/diffs/$from..$to/diff.json")) {
            return "$shared/$package/diffs/$from..$to";
        }
        return $local;
    }

    /** @var array<string, list<string>>|null package => versions with a snapshot in the surfaces repos */
    private ?array $repoSnapshots = null;

    /** @return array<string, list<string>> */
    private function repoSnapshots(): array
    {
        if ($this->repoSnapshots === null) {
            $this->repoSnapshots = [];
            foreach ($this->surfaces?->paths() ?? [] as $p) {
                if (preg_match('~^(.+)/([^/]+)/surface\.json$~', $p, $m) === 1 && !str_contains($m[1], '/diffs/')) {
                    $this->repoSnapshots[$m[1]][] = $m[2];
                }
            }
        }
        return $this->repoSnapshots;
    }

    public function generation(): int
    {
        return $this->generation;
    }

    private function generationRoot(): string
    {
        return rtrim($this->layout->storeRoot, '/') . '/b' . $this->generation;
    }

    /** The shared store's folder of this generation, or null (none configured, or built for another generation). */
    private function sharedGeneration(): ?string
    {
        if ($this->shared === null) {
            return null;
        }
        $dir = rtrim($this->shared, '/') . '/b' . $this->generation;
        return is_dir($dir) ? $dir : null;
    }

    /** Only Magento core packages are read from the shared store. */
    private function sharedRoot(string $package): ?string
    {
        return \CodeSurface\Core\CorePackages::isCore($package) ? $this->sharedGeneration() : null;
    }
}
