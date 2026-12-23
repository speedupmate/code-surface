<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Store\SurfacesRepo;

/**
 * Magento and Mage-OS releases as the surfaces repos describe them, for an instance without the sources repos: which
 * releases exist, their store packages, the Mage-OS map and package versions, from each branch's manifest and
 * snapshots. The packages a manifest leaves out for their licence are known by name and reason only.
 */
final class SurfacesReleases implements CoreReleases
{
    /** End of the reason a manifest gives for an addition: `<label> addition: …` */
    public const ADDITION = ' addition: no magento/* counterpart (not compared)';

    /** @var array<string, string>|null release => branch */
    private ?array $releases = null;
    /** @var array<string, array<string, mixed>> release => manifest */
    private array $manifests = [];

    public function __construct(private readonly SurfacesRepo $surfaces)
    {
    }

    /** @return array<string, string> release => branch */
    private function releases(): array
    {
        if ($this->releases === null) {
            $this->releases = [];
            foreach ($this->surfaces->branches() as $name => $b) {
                if (($b['set'] === Distributions::MAGENTO || Distributions::byId($b['set']) !== null) && $b['version'] !== '') {
                    $this->releases[$b['version']] = $name;
                }
            }
        }
        return $this->releases;
    }

    public function has(string $release): bool
    {
        return isset($this->releases()[$release]);
    }

    public function productVersions(): array
    {
        return Distributions::sort(array_map('strval', array_keys($this->releases())));
    }

    /** The version from the package's snapshot; '' for a package of the release that has none here (its licence). */
    public function packageVersion(string $release, string $package): ?string
    {
        $package = $package === CorePackages::FRAMEWORK ? CorePackages::ROOT_PART : $package;
        if (isset($this->excluded($release)[$package])) {
            return '';
        }
        if (!isset($this->manifest($release)['packages'][$package])) {
            return null;
        }
        $file = $this->surfaces->path("$package/$release/surface.json");
        $header = $file === null ? null : json_decode((string) file_get_contents($file), true);
        return (string) ($header['source']['package_version'] ?? '');
    }

    /** @return list<string> as CoreRepoSource::storePackages: every store package, the ones left out here included */
    public function storePackages(string $release): array
    {
        $out = array_map('strval', array_keys((array) ($this->manifest($release)['packages'] ?? []) + $this->excluded($release)));
        sort($out, SORT_STRING);
        return $out;
    }

    /** @return array<string, string> store packages of a release the surfaces repos leave out => the reason */
    public function excluded(string $release): array
    {
        $out = [];
        foreach ((array) ($this->manifest($release)['excluded'] ?? []) as $e) {
            if (!str_ends_with((string) $e['reason'], self::ADDITION)) {
                $out[(string) $e['package']] = (string) $e['reason'];
            }
        }
        return $out;
    }

    public function distributionMap(string $release): ?DistributionMap
    {
        $d = $this->manifest($release)['distribution'] ?? null;
        return is_array($d) ? DistributionMap::fromArray($d) : null;
    }

    /** @return array<string, mixed> */
    private function manifest(string $release): array
    {
        return $this->manifests[$release] ??= isset($this->releases()[$release]) ? $this->surfaces->manifest($this->releases()[$release]) : [];
    }
}
