<?php

declare(strict_types=1);

namespace CodeSurface\Version;

use Composer\Semver\Comparator;
use Composer\Semver\VersionParser;

/**
 * Version order and release-line classification of git tags (four-part and pre-release tags included).
 */
final class VersionOrder
{
    private static ?VersionParser $parser = null;

    public static function normalize(string $tag): ?string
    {
        try {
            return (self::$parser ??= new VersionParser())->normalize($tag);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /** @param list<string> $tags @return list<string> version order; unparseable tags last, byte order */
    public static function sort(array $tags): array
    {
        usort($tags, static function (string $a, string $b): int {
            $na = self::normalize($a);
            $nb = self::normalize($b);
            if ($na === null || $nb === null) {
                return ($na === null) <=> ($nb === null) ?: strcmp($a, $b);
            }
            return (Comparator::lessThan($na, $nb) ? -1 : (Comparator::greaterThan($na, $nb) ? 1 : 0)) ?: strcmp($a, $b);
        });
        return $tags;
    }

    public static function compare(string $a, string $b): int
    {
        return $a === $b ? 0 : (self::sort([$a, $b])[0] === $a ? -1 : 1);
    }

    public static function isStable(string $tag): bool
    {
        $n = self::normalize($tag);
        return $n !== null && VersionParser::parseStability($n) === 'stable';
    }

    /**
     * Release line: `major.minor` for stable tags; `<base>-<stability>` for pre-releases
     * (`1.4.0-beta`, `3.0.0-beta`); null when unparseable.
     */
    public static function line(string $tag): ?string
    {
        $n = self::normalize($tag);
        if ($n === null) {
            return null;
        }
        $parts = explode('.', preg_replace('~-.*$~', '', $n) ?? $n);
        if (self::isStable($tag)) {
            return $parts[0] . '.' . ($parts[1] ?? '0');
        }
        $base = (string) preg_replace('~[-.]?(alpha|beta|rc|dev|patch|a|b|p)[.-]?\d*$~i', '', $tag);
        return $base . '-' . VersionParser::parseStability($n);
    }
}
