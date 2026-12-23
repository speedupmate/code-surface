<?php

declare(strict_types=1);

namespace CodeSurface\Build;

use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\MarkdownRenderer;
use CodeSurface\Snapshot\SnapshotHeader;
use CodeSurface\Snapshot\SnapshotWriter;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreLayout;

/**
 * Builds a snapshot: materialise, select files, run extractors, validate, write, release.
 */
final class BuildPipeline
{
    public function __construct(
        private readonly ExtractorRegistry $registry,
        private readonly LocalCloneSource $source,
        private readonly StoreLayout $store,
        private readonly PackageConfig $config = new PackageConfig(['default_excludes' => [], 'packages' => []]),
        private readonly int $builderVersion = BuilderVersion::CURRENT,
        /** Data folder for the core vendor/ verification log (doctor); null: not logged */
        private readonly ?string $dataDir = null,
        /** Locks snapshot builds into the store; null: no locking (single-process tools and tests) */
        private readonly ?\CodeSurface\Store\StoreLock $lock = null,
    ) {
    }

    /** @param list<string>|null $only extractor ids (requires $outDir) */
    public function build(string $package, string $version, string|\CodeSurface\Source\VersionSource $clone, ?string $outDir = null, ?array $only = null): BuildReport
    {
        if ($outDir !== null || $this->lock === null) {
            return $this->buildUnlocked($package, $version, $clone, $outDir, $only);
        }
        // another process may have built it while this one waited: SnapshotExists, as for any existing snapshot
        return $this->lock->run("snapshot:$package@$version", fn (): BuildReport => $this->buildUnlocked($package, $version, $clone, null, $only));
    }

    /** @param list<string>|null $only */
    private function buildUnlocked(string $package, string $version, string|\CodeSurface\Source\VersionSource $clone, ?string $outDir, ?array $only): BuildReport
{
        if ($only !== null && $outDir === null) {
            throw new \InvalidArgumentException('--only builds are partial and never go into the store; pass --out');
        }
        $ordered = $this->registry->ordered($only);
        $materialised = is_string($clone) ? $this->source->materialise($clone, $package, $version) : $clone->materialise($package, $version);
        try {
            $tree = $materialised->tree($this->config->selectorFor($package));
            // a Mage-OS release serves magento/* names from the mage-os/* package that replaces them
            $provider = $materialised->extra['package'] ?? null;
            if ($tree->metadata->name !== '' && $tree->metadata->name !== $package && $tree->metadata->name !== $provider) {
                throw new \RuntimeException("The clone's composer.json at $version declares {$tree->metadata->name}, not $package");
            }
            $result = (new ExtractorRunner())->run($tree, $ordered);
            if (!is_string($clone) && $clone instanceof \CodeSurface\Core\CoreSource && $only === null) {
                // the result goes to this instance's verification log only, never into the snapshot: a core snapshot
                // depends on the release alone, so instances and the shared core store hold the same bytes (b9)
                $release = $materialised->extra['package_version'] ?? null;
                $this->verifyCore($clone, $package, $version, $result, $ordered, is_string($release) ? $release : null);
            }
            $versions = [];
            foreach ($ordered as $e) {
                $versions[$e->id()] = $e->version();
            }
            $header = SnapshotHeader::build($this->builderVersion, $tree, $materialised->sourceBlock(), $result, $versions);
            $dir = $outDir ?? $this->store->versionDir($this->builderVersion, $package, $version);
            $paths = (new SnapshotWriter(renderer: new MarkdownRenderer()))->write($dir, $header, $result->allItems());
            $counts = array_fill_keys(Kind::ids(), 0);
            foreach ($result->allItems() as $item) {
                $counts[$item->kind->value]++;
            }
            return new BuildReport($paths, $counts, array_map(static fn ($d) => $d->toArray(), $result->diagnostics));
        } finally {
            $materialised->release();
        }
    }

    /**
     * Verifies an existing snapshot of the installed release (from the shared core store) against this
     * instance's vendor/, like a local build does: the version first, then the items. Logged with the snapshot's
     * sha256, so it runs once per snapshot. Never fails.
     */
    public function verifySnapshot(\CodeSurface\Core\CoreSource $source, string $package, string $version, string $snapshotJson): void
    {
        $snapshot = json_decode($snapshotJson, true, 512, JSON_THROW_ON_ERROR);
        $installed = $source->materialiseInstalled($package, $version);
        if ($installed === null) {
            return;
        }
        $sha = hash('sha256', $snapshotJson);
        try {
            $release = (string) ($snapshot['source']['package_version'] ?? '');
            $installedVersion = (string) ($installed->extra['package_version'] ?? '');
            if ($release !== '' && $installedVersion !== '' && ltrim($installedVersion, 'v') !== ltrim($release, 'v')) {
                \CodeSurface\Core\CoreVerificationLog::recordVersionDiffers($package, $version, $installedVersion, $release, $this->dataDir, $sha);
                return;
            }
            $items = (new ExtractorRunner())->run($installed->tree($this->config->selectorFor($package)), $this->registry->ordered(null))->allItems();
            // compared as sets keyed by kind|key, each item in its canonical JSON form (the snapshot's own encoding)
            $byKey = static function (array $list): array {
                $out = [];
                foreach ($list as $i) {
                    $out["{$i['kind']}|{$i['key']}"] = $i;
                }
                ksort($out, SORT_STRING);
                return $out;
            };
            $vendor = $byKey(json_decode(\CodeSurface\Snapshot\CanonicalJson::encode(array_map(static fn ($i) => $i->toArray(), $items)), true));
            $release = $byKey($snapshot['items']);
            \CodeSurface\Core\CoreVerificationLog::record($package, $version, $vendor === $release, hash('sha256', (string) json_encode($release)), hash('sha256', (string) json_encode($vendor)), $this->dataDir, $sha);
        } finally {
            $installed->release();
        }
    }

    /**
     * Safeguard: for the shop's installed release, the same package is checked against vendor/. First the
     * version: a package installed at another version than the release pins (separately versioned service
     * packages such as module-saas-common) is `version-differs`; else the item hashes are compared, and a difference
     * is a patched vendor/ (`mismatch`). Neither fails the build: the snapshot is the release's, marked
     * `unverified`, and the result is logged for doctor and the check answers. Other releases are `unverified`.
     *
     * @param list<\CodeSurface\Extractor\Extractor> $ordered
     */
    private function verifyCore(\CodeSurface\Core\CoreSource $source, string $package, string $version, RunResult $result, array $ordered, ?string $releaseVersion): string
    {
        $installed = $source->materialiseInstalled($package, $version);
        if ($installed === null) {
            return 'unverified';
        }
        try {
            $installedVersion = (string) ($installed->extra['package_version'] ?? '');
            if ($releaseVersion !== null && $installedVersion !== '' && ltrim($installedVersion, 'v') !== ltrim($releaseVersion, 'v')) {
                \CodeSurface\Core\CoreVerificationLog::recordVersionDiffers($package, $version, $installedVersion, $releaseVersion, $this->dataDir);
                return 'unverified';
            }
            $vendor = (new ExtractorRunner())->run($installed->tree($this->config->selectorFor($package)), $ordered);
            $hash = static fn (RunResult $r): string => hash('sha256', \CodeSurface\Snapshot\CanonicalJson::encode(array_map(static fn ($i) => $i->toArray(), $r->allItems())));
            [$mirror, $local] = [$hash($result), $hash($vendor)];
            \CodeSurface\Core\CoreVerificationLog::record($package, $version, $mirror === $local, $mirror, $local, $this->dataDir);
            return $mirror === $local ? "vendor@$version" : 'unverified';
        } finally {
            $installed->release();
        }
    }
}
