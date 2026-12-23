<?php

declare(strict_types=1);

namespace CodeSurface\Version;

/**
 * Short versions in from/to ("1.3", "3", "3.0") resolve to the newest stable tag of that line or major
 * (1.3 -> 1.3.17). Exact tags are returned unchanged; anything else is left for the caller to reject.
 */
final class ShortVersion
{
    public static function isShort(string $v): bool
    {
        return preg_match('~^v?\d+(\.\d+)?$~', $v) === 1;
    }

    /**
     * @param list<string> $tags
     * @return array{0: string, 1: ?string} the version to use, and a note when it was resolved from a short form
     */
    public static function resolve(string $v, array $tags): array
    {
        if (in_array($v, $tags, true) || !self::isShort($v)) {
            return [$v, null];
        }
        $prefix = ltrim($v, 'v') . '.';
        $matching = array_values(array_filter($tags, static fn (string $t): bool => VersionOrder::isStable($t) && str_starts_with(ltrim($t, 'v'), $prefix)));
        if ($matching === []) {
            throw new \InvalidArgumentException("No stable tag matches the short version $v");
        }
        $sorted = VersionOrder::sort($matching);
        $newest = $sorted[count($sorted) - 1];
        return [$newest, "$v resolved to $newest (newest " . ltrim($v, 'v') . '.x tag)'];
    }
}
