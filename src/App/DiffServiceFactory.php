<?php

declare(strict_types=1);

namespace CodeSurface\App;

use CodeSurface\Diff\DiffService;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Pack\PackServices;
use CodeSurface\Store\StoreCatalog;

/** Wires the default DiffService (CLI, MCP tools, check service): on-demand endpoint builds, docs links. */
final class DiffServiceFactory
{
    /** The store catalog of this instance, with the shared core store when configured. */
    public static function catalog(string $store, \CodeSurface\Runtime\RuntimeConfig $rc): \CodeSurface\Store\StoreCatalog
    {
        return new \CodeSurface\Store\StoreCatalog(new \CodeSurface\Store\StoreLayout($store), \CodeSurface\Build\BuilderVersion::CURRENT, $rc->coreStore, self::surfaces($rc));
    }

    /** The instance's copies of the surfaces repos, or null when neither exists. */
    public static function surfaces(\CodeSurface\Runtime\RuntimeConfig $rc): ?\CodeSurface\Store\SurfacesRepo
    {
        $repo = new \CodeSurface\Store\SurfacesRepo([$rc->surfacesRepo, $rc->surfacesRepoPrivate], \CodeSurface\Build\BuilderVersion::CURRENT, self::surfacesCache($rc), \CodeSurface\Diff\Differ::VERSION);
        return $repo->available() === [] ? null : $repo;
    }

    /** Files read from the surfaces repos: `<data folder>/surfaces-cache` (group-writable, as the store), else under temp. */
    public static function surfacesCache(\CodeSurface\Runtime\RuntimeConfig $rc): string
    {
        if ($rc->dataDir !== null) {
            $dir = $rc->dataDir . '/surfaces-cache';
            try {
                \CodeSurface\Runtime\RuntimeConfig::makeSharedDir($dir, $rc->group);
                if (is_writable($dir)) {
                    return $dir;
                }
            } catch (\Throwable) {
            }
        }
        return $rc->tempRoot . '/code-surface-surfaces-cache-' . (function_exists('posix_geteuid') ? posix_geteuid() : 'x');
    }

    public static function lock(string $store, int $generation, \CodeSurface\Runtime\RuntimeConfig $rc): \CodeSurface\Store\StoreLock
    {
        return new \CodeSurface\Store\StoreLock($store, $generation, $rc->storeLockTimeout);
    }

    /** Core source: the one given (tests), else built once from the configuration when a core package is needed. */
    public static function coreSource(\CodeSurface\Runtime\RuntimeConfig $rc, ?\CodeSurface\Core\CoreSource $core = null): \Closure
    {
        return static function () use ($rc, &$core): \CodeSurface\Core\CoreSource {
            return $core ??= \CodeSurface\Core\CoreSources::forRuntime($rc);
        };
    }

    public static function fromOptions(?string $appRoot, string $store, ?string $clone, ?string $compat, StoreCatalog $catalog, \CodeSurface\Runtime\RuntimeConfig $rc, ?\Closure $coreSource = null, bool $sourcesOnly = false): DiffService
    {
        $packages = \CodeSurface\Package\PackageConfig::load();
        $registry = \CodeSurface\Extractor\DefaultExtractors::registry();
        \CodeSurface\Build\BuilderVersion::assertConsistent($registry->versions(), \CodeSurface\Build\BuilderVersion::map());
        $resolver = new \CodeSurface\Source\SourceResolver(AppContext::locatorOrNull($rc, $appRoot), $packages, $appRoot, $coreSource ?? self::coreSource($rc), AppContext::sourcesRepos($rc), $rc->tempRoot, $sourcesOnly, $catalog->surfaces());
        $pipeline = new \CodeSurface\Build\BuildPipeline($registry, new \CodeSurface\Source\LocalCloneSource($appRoot), new \CodeSurface\Store\StoreLayout($store), $packages, $catalog->generation(), $rc->dataDir, self::lock($store, $catalog->generation(), $rc));
        // --clone names the clone of the diffed package; the packages of a compat layer have their own
        $source = static fn (string $package) => $resolver->for($package, in_array($package, Packs::merge(static fn (Pack $p): array => $p->layerPackages()), true) ? null : $clone);
        $docs = \CodeSurface\Docs\DocsSources::load($rc->docs ?? '/nonexistent');
        $builder = new \CodeSurface\Diff\PipelineEndpointBuilder($pipeline, $source);
        $coverage = Packs::coverage();
        return new DiffService($catalog, RuleBook::default(), $builder, [
            new \CodeSurface\Docs\DocLinker($docs),
            $coverage === null ? new \CodeSurface\Diff\CoverageUnknown() : $coverage(new PackServices($source, $catalog, $builder, $docs, $compat)),
        ], $packages, self::lock($store, $catalog->generation(), $rc));
    }
}
