<?php

declare(strict_types=1);

namespace CodeSurface\Source;

/**
 * The release each release was made from, as far as versions and dates tell.
 *
 * - A patch release (`2.4.7-p2`) follows the one before it on its own line, the first one the release itself (`2.4.7`).
 *   No release of another line follows a patch release: `2.4.8` follows `2.4.7`.
 * - Every other release follows the highest lower version that was out on its date. Packages with parallel lines need
 *   this: a 1.3.17 younger than 3.0.0 is not what 3.0.0 was made from.
 * - Without the date of either release, the version alone decides.
 */
final class ReleaseOrder
{
    /**
     * @param list<string> $versions
     * @param array<string, int> $dates version => Unix time, where known
     * @return array<string, ?string> version => the version it follows; parents come before their children
     */
    public static function parents(array $versions, array $dates = []): array
    {
        $sorted = VersionSorter::sort(array_values(array_unique($versions)));
        $parents = [];
        $main = [];
        $lines = [];
        foreach ($sorted as $v) {
            [$base, $patch] = self::split($v);
            if ($patch !== null) {
                $lines[$base][$patch] = $v;
            } else {
                $main[] = $v;
            }
        }
        foreach ($main as $i => $v) {
            $parents[$v] = null;
            for ($j = $i - 1; $j >= 0; $j--) {
                $out = !isset($dates[$v], $dates[$main[$j]]) || $dates[$main[$j]] <= $dates[$v];
                if ($out) {
                    $parents[$v] = $main[$j];
                    break;
                }
            }
        }
        foreach ($lines as $base => $patches) {
            ksort($patches);
            $previous = array_key_exists((string) $base, $parents) ? (string) $base : null;
            foreach ($patches as $v) {
                $parents[$v] = $previous;
                $previous = $v;
            }
        }
        return $parents;
    }

    /** @return array{0: string, 1: ?int} the release and the number of its patch release */
    private static function split(string $version): array
    {
        return preg_match('~^(.+)-p(\d+)$~', $version, $m) === 1 ? [$m[1], (int) $m[2]] : [$version, null];
    }
}
