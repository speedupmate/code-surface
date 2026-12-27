<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\MaterialisedVersion;

/**
 * The core source of a run, release by release: the magento-sources repo where it has the release; else the surfaces
 * repos (release and package lists; their snapshots are ready-made, so nothing is built); else, as an opt-in fallback
 * (`core_mirror_fallback`, off by default), the Mage-OS mirror.
 */
final class CoreSources implements CoreSource, CoreReleases, \CodeSurface\Source\CodeSearch
{
    public function __construct(private readonly CoreRepoSource $repo, private readonly ?CoreMirrorSource $fallback, private readonly ?SurfacesReleases $surfaces = null)
    {
    }

    /** @param bool $withInstalled false for the shared core store: no installed release, so nothing is verified against this instance's vendor/ */
    public static function forRuntime(RuntimeConfig $rc, bool $withInstalled = true, bool $withMirror = true): self
    {
        $installed = $withInstalled && $rc->appRoot !== null && is_file($rc->appRoot . '/vendor/composer/installed.json') ? new InstalledCore($rc->appRoot) : null;
        $temp = (string) (realpath($rc->tempRoot) ?: $rc->tempRoot);
        $repo = new CoreRepoSource($rc->coreRepo, $installed, $temp, $rc->appRoot, PackageConfig::load());
        return new self($repo, $withMirror && $rc->coreMirrorFallback ? CoreMirrorSource::forRuntime($rc) : null,
            ($s = \CodeSurface\App\DiffServiceFactory::surfaces($rc)) === null ? null : new SurfacesReleases($s));
    }

    public function repo(): CoreRepoSource
    {
        return $this->repo;
    }

    /** Whether the sources repo has the release (its packages can be built here). */
    private function inRepo(string $release): bool
    {
        return $this->repo->available() && $this->repo->has($release);
    }

    /** Whether the sources repo or the surfaces repos know the release. */
    public function has(string $release): bool
    {
        return $this->inRepo($release) || ($this->surfaces?->has($release) ?? false);
    }

    /** @return list<string> the store packages of a release (CoreRepoSource::storePackages) */
    public function storePackages(string $release): array
    {
        if (!$this->has($release)) {
            throw new \InvalidArgumentException("Release $release is in neither the sources nor the surfaces repos");
        }
        return $this->inRepo($release) ? $this->repo->storePackages($release) : $this->surfaces->storePackages($release);
    }

    public function distributionMap(string $release): ?DistributionMap
    {
        return $this->inRepo($release) ? $this->repo->distributionMap($release) : $this->surfaces?->distributionMap($release);
    }

    /** Why a package of a release has no data here and cannot get any (left out of the surfaces repos, no sources repo), or null. */
    public function unavailable(string $release, string $package): ?string
    {
        return $this->inRepo($release) ? null : ($this->surfaces?->excluded($release)[$package] ?? null);
    }

    public function productVersions(): array
    {
        $repo = $this->repo->available() ? $this->repo->productVersions() : [];
        if ($this->surfaces !== null) {
            $repo = Distributions::sort(array_values(array_unique([...$repo, ...$this->surfaces->productVersions()])));
        }
        if ($this->fallback === null) {
            return $repo;
        }
        $more = array_values(array_diff($this->fallback->versions()->productVersions(), $repo));
        return [...$repo, ...$more];
    }

    public function packageVersion(string $release, string $package): ?string
    {
        if ($this->inRepo($release)) {
            return $this->repo->packageVersion($release, $package);
        }
        if ($this->surfaces?->has($release)) {
            return $this->surfaces->packageVersion($release, $package);
        }
        return $this->fallback?->versions()->packageVersion($release, CorePackages::composerName($package));
    }

    public function versions(): CoreReleases
    {
        return $this;
    }

    public function installedVersion(): ?string
    {
        return $this->repo->installedVersion();
    }

    public function tags(): array
    {
        return $this->productVersions();
    }

    public function file(string $tag, string $path): ?string
    {
        return null;
    }

    public function code(string $package, string $version, string $path): ?string
    {
        return $this->repo->code($package, $version, $path);
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        return $this->repo->filesWith($package, $version, $word);
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        if ($this->inRepo($version)) {
            return $this->repo->materialise($package, $version);
        }
        if ($this->fallback !== null) {
            return $this->fallback->materialise($package, $version);
        }
        if ($this->surfaces?->has($version)) {
            $why = $this->unavailable($version, $package);
            throw new \InvalidArgumentException($why !== null
                ? "$package $version is not in the surfaces repos ($why); building it here needs the sources repo {$this->repo->repo}"
                : (in_array($package, $this->surfaces->storePackages($version), true)
                    ? "$package $version cannot be built without the sources repo {$this->repo->repo}; its ready-made data is in the surfaces repos"
                    : CorePackages::composerName($package) . " is not part of release $version"));
        }
        throw new \InvalidArgumentException(sprintf(
            'Release %s is not in the core repo %s%s; set CODE_SURFACE_CORE_MIRROR_FALLBACK=1 (or config core_mirror_fallback) to download it from the Mage-OS mirror',
            $version,
            $this->repo->repo,
            $this->repo->available() ? '' : ' (not readable)',
        ));
    }

    public function installed(): ?InstalledCore
    {
        return $this->repo->installed();
    }

    public function materialiseInstalled(string $package, string $version): ?MaterialisedVersion
    {
        return $this->repo->materialiseInstalled($package, $version);
    }
}
