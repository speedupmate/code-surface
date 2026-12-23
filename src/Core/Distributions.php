<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Pack\Packs;
use CodeSurface\Version\VersionOrder;

/** Release labels: Magento's own (`2.4.9`) and those of the distributions the rule packs know (`<id>-<version>`). */
final class Distributions
{
    public const MAGENTO = 'magento';

    /** @return list<Distribution> */
    public static function all(): array
    {
        return Packs::distributions();
    }

    /** The distribution of a release label, or null for a Magento release. */
    public static function of(string $release): ?Distribution
    {
        foreach (self::all() as $d) {
            if (str_starts_with($release, $d->id() . '-')) {
                return $d;
            }
        }
        return null;
    }

    public static function byId(string $id): ?Distribution
    {
        foreach (self::all() as $d) {
            if ($d->id() === $id) {
                return $d;
            }
        }
        return null;
    }

    /** `magento` or the distribution's id */
    public static function idOf(string $release): string
    {
        return self::of($release)?->id() ?? self::MAGENTO;
    }

    public static function same(string $a, string $b): bool
    {
        return self::idOf($a) === self::idOf($b);
    }

    /** The version of a release label, without the distribution's prefix. */
    public static function version(string $release): string
    {
        $d = self::of($release);
        return $d === null ? $release : substr($release, strlen($d->id()) + 1);
    }

    /** Magento releases in version order, then those of each distribution. @param list<string> $releases @return list<string> */
    public static function sort(array $releases): array
    {
        $by = [self::MAGENTO => []] + array_fill_keys(array_map(static fn (Distribution $d): string => $d->id(), self::all()), []);
        foreach ($releases as $r) {
            $by[self::idOf($r)][] = self::version($r);
        }
        $out = [];
        foreach ($by as $id => $versions) {
            foreach (VersionOrder::sort($versions) as $v) {
                $out[] = $id === self::MAGENTO ? $v : "$id-$v";
            }
        }
        return $out;
    }

    /** The magento/* name of a distribution's package of the same name; other names as they are. */
    public static function storeName(string $package): string
    {
        foreach (self::all() as $d) {
            if (str_starts_with($package, $d->vendor())) {
                return 'magento/' . substr($package, strlen($d->vendor()));
            }
        }
        return $package;
    }
}
