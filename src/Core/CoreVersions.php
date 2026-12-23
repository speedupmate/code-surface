<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Version\VersionOrder;

/**
 * Product releases (2.4.7, 2.4.7-p10, …) and the version of each package in a release, from the mirror's
 * `magento/product-community-edition` metadata, following magento/* metapackages (security-package,
 * inventory-metapackage, …) for packages the product requires indirectly.
 */
final class CoreVersions implements CoreReleases
{
    public const PRODUCT = 'magento/product-community-edition';

    /** @var array<string, array<string, string>> product version => package => version */
    private array $resolved = [];

    public function __construct(public readonly MirrorClient $mirror)
    {
    }

    /** @return list<string> stable product releases (security releases included), version-sorted */
    public function productVersions(): array
    {
        $v = array_values(array_filter(array_map(static fn (array $e): string => (string) ($e['version'] ?? ''), $this->mirror->versions(self::PRODUCT)), VersionOrder::isStable(...)));
        return VersionOrder::sort(array_values(array_unique($v)));
    }

    /** Version of a composer package in a product release, or null when the release does not contain it. */
    public function packageVersion(string $productVersion, string $package): ?string
    {
        return $this->requirements($productVersion)[$package] ?? null;
    }

    /** @return array<string, string> */
    public function requirements(string $productVersion): array
    {
        if (isset($this->resolved[$productVersion])) {
            return $this->resolved[$productVersion];
        }
        $entry = $this->mirror->entry(self::PRODUCT, $productVersion)
            ?? throw new \InvalidArgumentException("Magento $productVersion is not a release on the core mirror {$this->mirror->baseUrl}");
        $out = [];
        $queue = [(array) ($entry['require'] ?? [])];
        $seen = [];
        while ($queue !== []) {
            foreach (array_shift($queue) as $name => $constraint) {
                if (!str_starts_with((string) $name, 'magento/') || isset($out[$name])) {
                    continue;
                }
                $out[$name] = (string) $constraint;
                // metapackages (security-package, inventory-metapackage, page-builder, …) pin their own modules
                if (!isset($seen[$name]) && (str_contains($name, 'metapackage') || in_array($name, ['magento/security-package', 'magento/page-builder'], true))) {
                    $seen[$name] = true;
                    $sub = $this->mirror->entry($name, (string) $constraint);
                    if ($sub !== null) {
                        $queue[] = (array) ($sub['require'] ?? []);
                    }
                }
            }
        }
        return $this->resolved[$productVersion] = $out;
    }

    /** @return array{url: string, shasum: ?string, version: string} */
    public function dist(string $productVersion, string $package): array
    {
        $version = $this->packageVersion($productVersion, $package)
            ?? throw new \InvalidArgumentException("$package is not part of Magento $productVersion");
        $entry = $this->mirror->entry($package, $version)
            ?? throw new \RuntimeException("The core mirror has no $package $version (Magento $productVersion)");
        return ['url' => (string) ($entry['dist']['url'] ?? ''), 'shasum' => $entry['dist']['shasum'] ?? null, 'version' => $version];
    }
}
