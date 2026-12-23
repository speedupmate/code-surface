<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Helpers for building keys. Path segments that contain "/", "%" or whitespace are
 * percent-encoded so that "/" always separates segments.
 */
final class Key
{
    public static function segment(string $value): string
    {
        return (string) preg_replace_callback(
            '~[%/\s]~u',
            static fn (array $m): string => rawurlencode($m[0]),
            $value,
        );
    }

    /** Event names and other free-form tail values: only whitespace and "%" are encoded. */
    public static function name(string $value): string
    {
        return (string) preg_replace_callback(
            '~[%\s]~u',
            static fn (array $m): string => rawurlencode($m[0]),
            $value,
        );
    }
}
