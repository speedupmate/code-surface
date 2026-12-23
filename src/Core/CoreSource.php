<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Source\VersionSource;

/** A source of Magento core packages per release, with the shop's vendor/ copy for verification. */
interface CoreSource extends VersionSource
{
    public function versions(): CoreReleases;

    /** The installed release label (`2.4.9`, `mageos-4.2.0`), or null when unknown. */
    public function installedVersion(): ?string;

    /** The package from the shop's vendor/ when $version is the installed release, else null. */
    public function materialiseInstalled(string $package, string $version): ?MaterialisedVersion;

    /** The shop's installed Magento (packages, edition), or null when unknown. */
    public function installed(): ?InstalledCore;
}
