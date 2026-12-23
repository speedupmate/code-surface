<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/** Releases and package versions of a core source (the magento-sources repo, or the Mage-OS mirror fallback). */
interface CoreReleases
{
    /** @return list<string> release labels, version-sorted (Magento `2.4.9`, Mage-OS `mageos-2.0.0`) */
    public function productVersions(): array;

    /** Version of a store package (`magento/module-quote`, `magento/framework`) in a release, or null. */
    public function packageVersion(string $release, string $package): ?string;
}
