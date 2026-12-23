<?php

declare(strict_types=1);

namespace CodeSurface\Support;

/**
 * Patterns over text of other people's packages. PHP answers `false` or `null` when a pattern gives up (backtrack or
 * stack limit): read as "no match", that would hide what the text holds, so it is an error here.
 */
final class Regex
{
    /**
     * @param array<array-key, mixed>|null $m
     * @param-out array<array-key, mixed> $m
     */
    public static function matchAll(string $pattern, string $text, ?array &$m = null, int $flags = 0): int
    {
        $n = preg_match_all($pattern, $text, $m, $flags);
        return $n === false ? throw self::error($pattern) : $n;
    }

    public static function replace(string $pattern, string $by, string $text): string
    {
        return preg_replace($pattern, $by, $text) ?? throw self::error($pattern);
    }

    private static function error(string $pattern): RegexError
    {
        return new RegexError('A pattern gave up (' . preg_last_error_msg() . '), so the text was not fully read: ' . substr($pattern, 0, 60));
    }
}
