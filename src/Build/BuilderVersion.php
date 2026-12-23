<?php

declare(strict_types=1);

namespace CodeSurface\Build;

use CodeSurface\Support\Paths;

/**
 * Store generation N (var/store/b<N>/). Bump whenever any extractor version is bumped, and add the
 * new entry to config/builder-versions.php.
 */
final class BuilderVersion
{
    public const CURRENT = 11;

    /** @return array<int, array<string, int>> */
    public static function map(?string $file = null): array
    {
        return require ($file ?? Paths::toolRoot() . '/config/builder-versions.php');
    }

    /**
     * @param array<string, int> $registered extractor id => version of the registered extractors
     * @param array<int, array<string, int>> $map
     */
    public static function assertConsistent(array $registered, array $map, int $current = self::CURRENT): void
    {
        if (!isset($map[$current])) {
            throw new \LogicException("config/builder-versions.php has no entry for builder version $current");
        }
        $expected = $map[$current];
        ksort($expected, SORT_STRING);
        ksort($registered, SORT_STRING);
        if ($expected === $registered) {
            return;
        }
        $diff = [];
        foreach (array_unique([...array_keys($expected), ...array_keys($registered)]) as $id) {
            if (($expected[$id] ?? null) !== ($registered[$id] ?? null)) {
                $diff[] = sprintf('%s (builder %d expects %s, registered %s)', $id, $current, $expected[$id] ?? 'none', $registered[$id] ?? 'none');
            }
        }
        sort($diff, SORT_STRING);
        throw new \LogicException('Extractor versions changed without a builder version bump: ' . implode('; ', $diff)
            . '. Bump BuilderVersion::CURRENT and add a new entry to config/builder-versions.php.');
    }
}
