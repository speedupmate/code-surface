<?php

declare(strict_types=1);

namespace CodeSurface\Support;

/**
 * Child PHP processes of the tool (parallel builds) run with this process's memory_limit. Without it they start with
 * php.ini's value, or PHP's default 128M where there is no php.ini (php:8.4-cli-alpine on the host), whatever `-d`
 * the parent got.
 */
final class PhpWorker
{
    /**
     * The largest store package needs about 621 MB (magento/module-catalog, 2026-12-21); a build fails above 80 % of
     * the limit (CoreMirrorSource::assertFitsMemory), so workers need at least 1 GB.
     */
    public const MEMORY_FLOOR_MB = 1024;

    /** @param list<string> $args @return list<string> PHP binary, the inherited -d flags, then $args */
    public static function command(array $args, ?string $memoryLimit = null): array
    {
        return [PHP_BINARY, '-d', 'memory_limit=' . ($memoryLimit ?? (string) ini_get('memory_limit')), ...$args];
    }

    /** Null when workers started now can build every package; else what to do. */
    public static function memoryProblem(?string $memoryLimit = null): ?string
    {
        $limit = $memoryLimit ?? (string) ini_get('memory_limit');
        $bytes = \CodeSurface\Core\CoreMirrorSource::limitBytes($limit);
        if ($bytes < 0 || $bytes >= self::MEMORY_FLOOR_MB * 1048576) {
            return null;
        }
        return sprintf('memory_limit is %s; build workers inherit it and need at least %dM (magento/module-catalog needs about 621 MB). Run with php -d memory_limit=4G (or -1).', $limit, self::MEMORY_FLOOR_MB);
    }
}
