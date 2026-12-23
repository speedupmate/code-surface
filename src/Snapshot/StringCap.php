<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Strings over 200 characters are replaced by a hash marker.
 */
final class StringCap
{
    public const LIMIT = 200;

    public static function apply(string $value): string
    {
        if (mb_strlen($value, 'UTF-8') <= self::LIMIT) {
            return $value;
        }
        return '…sha256:' . substr(hash('sha256', $value), 0, 16) . ' len:' . strlen($value);
    }

    public static function exceeds(string $value): bool
    {
        return mb_strlen($value, 'UTF-8') > self::LIMIT;
    }
}
