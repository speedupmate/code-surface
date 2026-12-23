<?php

declare(strict_types=1);

namespace CodeSurface\Support;

final class Paths
{
    public static function toolRoot(): string
    {
        return dirname(__DIR__, 2);
    }

    /** First ancestor of $start that contains app/etc/env.php (the Magento application root). */
    public static function findAppRoot(?string $start = null): ?string
    {
        $dir = realpath($start ?? self::toolRoot()) ?: null;
        while ($dir !== null && $dir !== '/' && $dir !== '') {
            if (is_file($dir . '/app/etc/env.php')) {
                return $dir;
            }
            $parent = dirname($dir);
            $dir = $parent === $dir ? null : $parent;
        }
        return null;
    }

    public static function isInside(string $path, string $root): bool
    {
        $p = rtrim($path, '/') . '/';
        $r = rtrim($root, '/') . '/';
        return str_starts_with($p, $r);
    }

    public static function removeDir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }
}
