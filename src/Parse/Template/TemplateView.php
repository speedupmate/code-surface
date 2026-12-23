<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Template;

/**
 * Non-PHP view of a .phtml file: PHP regions are replaced by "__PHP__" plus the newlines they held,
 * so offsets map to the original line numbers. Input for extractors only, never snapshot content.
 */
final class TemplateView
{
    public const PLACEHOLDER = '__PHP__';

    /** @var list<int> offsets of line starts */
    private array $lineStarts;

    public function __construct(public readonly string $path, public readonly string $html)
    {
        $starts = [0];
        $offset = 0;
        while (($pos = strpos($html, "\n", $offset)) !== false) {
            $starts[] = $pos + 1;
            $offset = $pos + 1;
        }
        $this->lineStarts = $starts;
    }

    public function lineAt(int $offset): int
    {
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return $lo + 1;
    }

    /** @return list<array{content: string, offset: int}> inline <script> bodies (src= scripts have empty content) */
    public function scripts(): array
    {
        $out = [];
        if (\CodeSurface\Support\Regex::matchAll('~<script\b[^>]*>(.*?)</script\s*>~is', $this->html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($m as $match) {
                $out[] = ['content' => $match[1][0], 'offset' => $match[1][1]];
            }
        }
        return $out;
    }
}
