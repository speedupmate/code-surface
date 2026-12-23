<?php

declare(strict_types=1);

namespace CodeSurface\Package;

/**
 * Which shared repos may hold a package.
 *
 * - `public`: open-source licences. Goes into `magento-sources` / `magento-surfaces`.
 * - `private`: commercial packages of a separate rule pack. Goes into `magento-sources-private` / `hyva-surfaces-private`.
 * - `local-only`: `proprietary` or no licence in a Magento / Mage-OS release lock (Page Builder, AWS S3, …), Adobe
 *   Commerce packages, and anything unknown. Never in a shared surfaces repo; built locally when needed.
 *
 * The configured class (config/packages.php `sharing`) wins; Magento and Mage-OS packages are classed by their lock
 * entry's `license`.
 */
final class Sharing
{
    public const PUBLIC = 'public';
    public const PRIVATE = 'private';
    public const LOCAL_ONLY = 'local-only';

    /** Licences that make a package public (SPDX ids; dual licences need one of them). */
    public const OPEN_LICENCES = ['OSL-3.0', 'AFL-3.0', 'MIT', 'BSD-2-Clause', 'BSD-3-Clause', 'Apache-2.0', 'LGPL-2.1-only', 'LGPL-3.0-only', 'LGPL-2.1-or-later', 'LGPL-3.0-or-later'];

    /** @param array<string, mixed>|null $lockEntry the package's entry in a release's composer.lock */
    public static function of(string $package, PackageConfig $config, ?array $lockEntry = null): string
    {
        $configured = $config->sharing($package);
        if ($configured !== null) {
            return $configured;
        }
        if ($lockEntry === null) {
            return self::LOCAL_ONLY;
        }
        $licences = array_values(array_filter((array) ($lockEntry['license'] ?? []), 'is_string'));
        if ($licences === [] || in_array('proprietary', $licences, true)) {
            return self::LOCAL_ONLY;
        }
        return array_intersect($licences, self::OPEN_LICENCES) !== [] ? self::PUBLIC : self::LOCAL_ONLY;
    }

    /** The surfaces repo of a class; none for local-only. */
    public static function surfacesRepo(string $class): ?string
    {
        return match ($class) {
            self::PUBLIC => \CodeSurface\Store\WantedBranches::SURFACES,
            self::PRIVATE => \CodeSurface\Store\WantedBranches::SURFACES_PRIVATE,
            default => null,
        };
    }

    /** The sources repo of a class is `magento-sources` plus this; none for local-only. */
    public static function repoSuffix(string $class): ?string
    {
        return match ($class) {
            self::PUBLIC => '',
            self::PRIVATE => '-private',
            default => null,
        };
    }

    /** Refuses a package of another class than the repo's (`public` or `private`). */
    public static function assertAllowed(string $package, string $class, string $repoClass): void
    {
        if ($class !== $repoClass) {
            throw new \InvalidArgumentException("$package is $class: it may not go into a $repoClass repo" . ($class === self::LOCAL_ONLY ? ' (proprietary, unlicensed or Commerce packages stay local)' : ''));
        }
    }
}
