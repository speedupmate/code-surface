<?php

declare(strict_types=1);

namespace CodeSurface\Pack\MageOs;

use CodeSurface\Core\Distribution;
use CodeSurface\Core\DistributionMap;

/**
 * Mage-OS releases: `mageos-<version>`, branches `mageos-<version>` in the sources repo and
 * `surface/mage-os-<version>` in the surfaces repo. How a release relates to Magento is read from
 * its composer.lock:
 *
 * - base release: `extra.magento_version` of `mage-os/product-community-edition` (every Mage-OS lock has it),
 *   cross-checked with the product's `replace` of `magento/product-community-edition` where present (3.x and later);
 * - package map: each `mage-os/*` package's `replace` of `magento/*`. In the 27 locks with replace data (2026-12-20)
 *   every one maps `mage-os/X` to `magento/X`. A lock without any (mageos-1.0.2) falls back to that name rule;
 * - additions: `mage-os/*` packages without a `magento/*` counterpart (Mage-OS only: listed, never compared).
 */
final class MageOs implements Distribution
{
    public const PRODUCT = 'mage-os/product-community-edition';
    public const MAGENTO_PRODUCT = 'magento/product-community-edition';

    public function id(): string
    {
        return 'mageos';
    }

    public function label(): string
    {
        return 'Mage-OS';
    }

    public function product(): string
    {
        return self::PRODUCT;
    }

    public function vendor(): string
    {
        return 'mage-os/';
    }

    public function isRelease(string $version): bool
    {
        return preg_match('~^\d+\.\d+\.\d+$~', $version) === 1;
    }

    /** Patch releases share a line: `2.0.1` is in `2.0`. */
    public function line(string $version): string
    {
        return preg_match('~^\d+\.\d+~', $version, $m) === 1 ? $m[0] : $version;
    }

    public function branchPrefix(): string
    {
        return 'mage-os';
    }

    public function nameRuleNote(): string
    {
        return 'its lock has no replace data, so mage-os/X is taken as magento/X (the rule every other Mage-OS lock follows)';
    }

    public function map(string $release, array $lock): DistributionMap
    {
        $packages = array_values(array_filter((array) ($lock['packages'] ?? []), static fn ($p): bool => is_array($p) && isset($p['name']) && str_starts_with((string) $p['name'], 'mage-os/')));
        $product = null;
        foreach ($packages as $p) {
            if ($p['name'] === self::PRODUCT) {
                $product = $p;
            }
        }
        $base = isset($product['extra']['magento_version']) ? (string) $product['extra']['magento_version'] : null;
        $replacedBase = isset($product['replace'][self::MAGENTO_PRODUCT]) ? (string) $product['replace'][self::MAGENTO_PRODUCT] : null;
        $check = match (true) {
            $replacedBase === null => null,
            $base === null => null,
            $replacedBase === $base => "matches the product's replace of " . self::MAGENTO_PRODUCT . " ($replacedBase)",
            default => "differs from the product's replace of " . self::MAGENTO_PRODUCT . " ($replacedBase)",
        };
        $from = $base !== null ? 'extra.magento_version of ' . self::PRODUCT : ($replacedBase !== null ? 'replace of ' . self::MAGENTO_PRODUCT . ' by ' . self::PRODUCT : 'unknown');
        $base ??= $replacedBase;

        $map = [];
        $additions = [];
        $anyReplace = false;
        foreach ($packages as $p) {
            $replaced = array_values(array_filter(array_keys((array) ($p['replace'] ?? [])), static fn (string $n): bool => str_starts_with($n, 'magento/')));
            $anyReplace = $anyReplace || $replaced !== [];
            foreach ($replaced as $n) {
                $map[$n] ??= (string) $p['name'];
            }
            if ($replaced === []) {
                $additions[] = (string) $p['name'];
            }
        }
        $nameRule = !$anyReplace && $packages !== [];
        if ($nameRule) {
            // no replace data at all (mageos-1.0.2): mage-os/X stands for magento/X, as in every lock that has them
            $map = [];
            foreach ($packages as $p) {
                $map['magento/' . substr((string) $p['name'], 8)] = (string) $p['name'];
            }
            $additions = [];
        }
        ksort($map, SORT_STRING);
        sort($additions, SORT_STRING);
        return new DistributionMap($release, $base, $from, $check, $map, array_values(array_unique($additions)), $nameRule);
    }
}
