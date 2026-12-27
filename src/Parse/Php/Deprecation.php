<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use CodeSurface\Snapshot\StringCap;

/** The `@deprecated` tag of a comment. */
final class Deprecation
{
    /**
     * What a comment's own `@deprecated` tag says, with its continuation lines and `@see`; null without the tag. The tag
     * starts a line: one inside a `@param` line is about that parameter, not about the commented member.
     */
    public static function of(string $comment): ?string
    {
        $lines = [];
        foreach (preg_split('~\R~', $comment) ?: [] as $line) {
            // without the comment marks, and the PHP tags around a comment in a template
            $line = (string) preg_replace('~^\s*(?:<\?(?:php|=)?\s*)?(?:/\*+|//+|\*(?!/))?\s*|\s*(?:\*+/)?\s*(?:\?>)?\s*$~', '', $line);
            $lines[] = trim($line, " \t*");
        }
        $text = null;
        $see = null;
        $open = false;
        foreach ($lines as $line) {
            if ($text === null) {
                if (preg_match('~^@deprecated\b(.*)$~s', $line, $m) === 1) {
                    $text = trim($m[1]);
                    $open = true;
                }
                continue;
            }
            if (preg_match('~^@see\s+(\S+)~', $line, $m) === 1) {
                $see ??= $m[1];
            }
            if ($line === '' || $line[0] === '@') {
                $open = false;
            } elseif ($open) {
                $text = trim("$text $line");
            }
        }
        if ($text === null) {
            return null;
        }
        if ($see !== null && !str_contains($text, $see)) {
            $text = trim(rtrim($text, '.') . ($text === '' ? '' : '. ') . "See $see");
        }
        if (StringCap::exceeds($text)) {
            $text = (string) preg_replace('~\s+\S*$~u', '', mb_substr($text, 0, StringCap::LIMIT - 1, 'UTF-8')) . '…';
        }
        return $text;
    }

    /**
     * The tag for what is declared on a line of a script or template: a comment on the line itself, or the comments directly
     * above it.
     *
     * @param list<string> $lines the file's lines @param int $line 1-based
     */
    public static function above(array $lines, int $line): ?string
    {
        if (preg_match('~(?://|/\*).*?(@deprecated\b.*)$~', $lines[$line - 1] ?? '', $m) === 1) {
            return self::of($m[1]);
        }
        $end = $line - 2;
        while ($end >= 0) {
            while ($end >= 0 && trim($lines[$end]) === '') {
                $end--;
            }
            $start = $end;
            if ($end < 0) {
                return null;
            }
            if (preg_match('~\*/\s*(?:\?>)?\s*$~', $lines[$end]) === 1) {
                while ($start >= 0 && !str_contains($lines[$start], '/*')) {
                    $start--;
                }
                if ($start < 0 || preg_match('~^\s*(?:<\?(?:php|=)?\s*)?/\*~', $lines[$start]) !== 1) {
                    return null; // a comment after code belongs to that code
                }
            } elseif (preg_match('~^\s*//~', $lines[$end]) !== 1) {
                return null;
            }
            $text = self::of(implode("\n", array_slice($lines, $start, $end - $start + 1)));
            if ($text !== null) {
                return $text;
            }
            $end = $start - 1;
        }
        return null;
    }
}
