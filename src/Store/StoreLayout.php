<?php

declare(strict_types=1);

namespace CodeSurface\Store;

/**
 * var/store/b<N>/<vendor>/<package>/<version>/.
 */
final class StoreLayout
{
    public function __construct(public readonly string $storeRoot)
    {
    }

    public function versionDir(int $builderVersion, string $package, string $version): string
    {
        self::assertPackage($package);
        self::assertVersion($version);
        if ($builderVersion < 1) {
            throw new \InvalidArgumentException('Builder version must be >= 1');
        }
        return rtrim($this->storeRoot, '/') . '/b' . $builderVersion . '/' . $package . '/' . $version;
    }

    public function diffDir(int $builderVersion, string $package, string $from, string $to): string
    {
        self::assertVersion($to);
        return dirname($this->versionDir($builderVersion, $package, $from)) . "/diffs/$from..$to";
    }

    public static function isPackage(string $package): bool
    {
        return preg_match('~^[a-z0-9]([_.-]?[a-z0-9]+)*/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$~D', $package) === 1;
    }

    private static function assertPackage(string $package): void
    {
        if (!self::isPackage($package)) {
            throw new \InvalidArgumentException("Not a composer package name: $package");
        }
    }

    private static function assertVersion(string $version): void
    {
        if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._+-]*$~D', $version) !== 1) {
            throw new \InvalidArgumentException("Unsafe version string for a folder name: $version");
        }
    }
}
