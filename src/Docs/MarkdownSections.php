<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

/**
 * Splits a Markdown file (python-markdown + admonitions) into entries with heading path, anchor and line.
 */
final class MarkdownSections
{
    /** @return list<DocEntry> */
    public static function parse(string $file, string $markdown): array
    {
        $lines = preg_split('~\R~', $markdown) ?: [];
        $slug = new Slugify();
        $headings = [];      // level => [title, anchor]
        $admonitions = [];   // stack of [indent, title]
        $entries = [];
        $current = null;     // [type, line, text, indent]
        $inCode = false;
        $inFront = isset($lines[0]) && trim($lines[0]) === '---';
        $flush = static function () use (&$current, &$entries, &$headings, &$admonitions, $file): void {
            if ($current === null) {
                return;
            }
            $path = array_map(static fn (array $h): string => $h[0], $headings);
            foreach ($admonitions as $a) {
                if ($a[1] !== '') {
                    $path[] = $a[1];
                }
            }
            $anchor = $headings === [] ? '' : $headings[array_key_last($headings)][1];
            $entries[] = new DocEntry($file, array_values($path), $anchor, $current[1], $current[0], self::spans($current[2]), $current[2]);
            $current = null;
        };
        foreach ($lines as $i => $raw) {
            $n = $i + 1;
            if ($inFront) {
                if ($i > 0 && trim($raw) === '---') {
                    $inFront = false;
                }
                continue;
            }
            if (preg_match('/^\s*(```|~~~)/', $raw) === 1) {
                $flush();
                $inCode = !$inCode;
                continue;
            }
            if ($inCode) {
                continue;
            }
            $indent = strlen($raw) - strlen(ltrim($raw, ' '));
            $trim = trim($raw);
            if ($trim !== '') {
                while ($admonitions !== [] && $indent <= $admonitions[array_key_last($admonitions)][0]) {
                    $flush();
                    array_pop($admonitions);
                }
            }
            if (preg_match('~^(#{1,6})\s+(.*?)\s*#*\s*$~', $raw, $m) === 1) {
                $flush();
                $level = strlen($m[1]);
                foreach (array_keys($headings) as $l) {
                    if ($l >= $level) {
                        unset($headings[$l]);
                    }
                }
                $headings[$level] = [trim(str_replace('`', '', $m[2])), $slug->unique($m[2])];
                ksort($headings);
                $admonitions = [];
                continue;
            }
            if (preg_match('~^(\s*)(\?\?\?\+?|!!!)\s+[\w-]+(?:\s+"([^"]*)")?~', $raw, $m) === 1) {
                $flush();
                $admonitions[] = [strlen($m[1]), $m[3] ?? ''];
                continue;
            }
            if ($trim === '' || str_starts_with($trim, '<!--') || str_starts_with($trim, '|')) {
                $flush();
                continue;
            }
            if (preg_match('~^\s*([-*+]|\d+\.)\s+(.*)$~', $raw, $m) === 1) {
                $flush();
                $current = ['bullet', $n, $m[2], $indent];
                continue;
            }
            if ($current !== null && ($current[0] === 'paragraph' || $indent > $current[3])) {
                $current[2] .= ' ' . $trim;
                continue;
            }
            $flush();
            $current = ['paragraph', $n, $trim, $indent];
        }
        $flush();
        return $entries;
    }

    /** @return list<string> inline code spans and bold spans */
    private static function spans(string $text): array
    {
        $out = [];
        if (\CodeSurface\Support\Regex::matchAll('~(?<!`)`([^`]+)`(?!`)~', $text, $m) > 0) {
            array_push($out, ...$m[1]);
        }
        if (\CodeSurface\Support\Regex::matchAll('~\*\*([^*]+)\*\*~', $text, $m) > 0) {
            foreach ($m[1] as $b) {
                // bold spans often wrap code spans, which are already collected
                if (!str_contains($b, '`')) {
                    $out[] = $b;
                }
            }
        }
        return array_values(array_unique(array_map('trim', $out)));
    }
}
