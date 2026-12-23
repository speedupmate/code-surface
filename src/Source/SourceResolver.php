<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Package\PackageConfig;

/**
 * Picks the version source for a package: an explicit --clone, else the shop's local clone, else the
 * package's configured public repository. Public sources are cached per package.
 */
final class SourceResolver
{
    /** @var array<string, VersionSource> */
    private array $cache = [];

    public function __construct(
        private readonly ?CloneLocator $locator,
        private readonly PackageConfig $config,
        private readonly ?string $appRoot,
        /** Builds the Magento core source when a core package is asked for; null: core packages fail */
        private readonly ?\Closure $coreSource = null,
        /** @var array<string, string> sharing class => sources repo: read when the instance has no clone */
        private readonly array $sourcesRepos = [],
        private readonly ?string $tempRoot = null,
        /** Shared builds (surfaces repo): the sources repos only, never a clone or a public URL, so snapshots name the same source everywhere */
        private readonly bool $sourcesOnly = false,
        /** The surfaces repos: a package's versions where the instance has no sources repo; never for shared builds */
        private readonly ?\CodeSurface\Store\SurfacesRepo $surfaces = null,
    ) {
    }

    public function for(string $package, ?string $explicitClone = null): VersionSource
    {
        if ($explicitClone !== null) {
            $path = realpath($explicitClone) ?: throw new \InvalidArgumentException("--clone does not exist: $explicitClone");
            return new ClonePathSource(new LocalCloneSource($this->appRoot), $path);
        }
        if (isset($this->cache[$package])) {
            return $this->cache[$package];
        }
        if (\CodeSurface\Core\CorePackages::isCore($package)) {
            // Magento core comes from the core mirror, never from a clone
            // magento-sources repo by default; the Mage-OS mirror only as an opt-in fallback
            return $this->cache[$package] = ($this->coreSource ?? throw new \RuntimeException("No core source for $package"))();
        }
        $url = $this->config->publicUrl($package);
        $localError = null;
        // the sources repo of the package's sharing class
        $prefix = $this->config->sourcesBranch($package);
        $repo = $this->sourcesRepos[\CodeSurface\Package\Sharing::of($package, $this->config)] ?? null;
        $fromRepo = null;
        if ($prefix !== null && $repo !== null) {
            $fromRepo = new SourcesRepoSource($repo, $package, $prefix, (string) (realpath($this->tempRoot ?? sys_get_temp_dir()) ?: sys_get_temp_dir()));
            $fromRepo = $fromRepo->available() ? $fromRepo : null;
        }
        if ($fromRepo === null && $this->surfaces !== null && !$this->sourcesOnly) {
            $ready = new SurfacesSource($this->surfaces, $package);
            $fromRepo = $ready->available() ? $ready : null;
        }
        if ($this->locator !== null && !$this->sourcesOnly) {
            try {
                // versions the clone lacks (a fork, a clone behind its remote) come from the sources repo
                return $this->cache[$package] = new ClonePathSource(new LocalCloneSource($this->appRoot), $this->locator->locate($package), $fromRepo);
            } catch (\RuntimeException $e) {
                $localError = $e;
            }
        }
        // no clone: the sources repo (or the surfaces repos), then the public URL
        if ($fromRepo !== null) {
            return $this->cache[$package] = $fromRepo;
        }
        if ($this->sourcesOnly) {
            throw new \RuntimeException("$package is not in the sources repo " . ($repo ?? '(none for its sharing class)') . ': shared builds read the sources repos only');
        }
        if ($url !== null) {
            return $this->cache[$package] = new PublicRepositorySource($url, $this->appRoot);
        }
        if ($prefix !== null && $repo !== null) {
            throw new \RuntimeException("No versions of $package: neither the surfaces repos nor $repo have any, or they are missing. Clone the data repos (README, Get started), or provide a clone of the package."
                . ($localError === null ? '' : ' ' . $localError->getMessage()), 0, $localError);
        }
        throw $localError ?? new \RuntimeException("No source for $package: no local clone and no public_url in config/packages.php");
    }
}
