<?php

declare(strict_types=1);

namespace CodeSurface\Source;

final class VersionSorter
{
    /** @param list<string> $tags @return list<string> version order; non-version tags last, byte order */
    public static function sort(array $tags): array
    {
        usort($tags, static function (string $a, string $b): int {
            $va = preg_match('~^v?\d+(\.\d+)*(-[A-Za-z0-9.]+)?$~', $a) === 1;
            $vb = preg_match('~^v?\d+(\.\d+)*(-[A-Za-z0-9.]+)?$~', $b) === 1;
            if ($va !== $vb) {
                return $va ? -1 : 1;
            }
            return ($va ? version_compare(ltrim($a, 'v'), ltrim($b, 'v')) : 0) ?: strcmp($a, $b);
        });
        return $tags;
    }
}
