<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

/**
 * python-markdown's default toc slugify (as used by the published docs), with per-file duplicates
 * suffixed _1, _2.
 */
final class Slugify
{
    /** @var array<string, int> */
    private array $seen = [];

    public static function slug(string $heading): string
    {
        // inline markup: code spans, emphasis, links [text](url) -> text
        $text = (string) preg_replace('~\[([^\]]*)\]\([^)]*\)~', '$1', $heading);
        $text = str_replace(['`', '*'], '', $text);
        $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_KD);
        $text = (string) preg_replace('~[^\x00-\x7F]~', '', $text);
        $text = strtolower(trim((string) preg_replace('~[^\w\s-]~', '', $text)));
        return (string) preg_replace('~[-\s]+~', '-', $text);
    }

    public function unique(string $heading): string
    {
        $base = self::slug($heading);
        if (!isset($this->seen[$base])) {
            $this->seen[$base] = 0;
            return $base;
        }
        $n = ++$this->seen[$base];
        $candidate = $base . '_' . $n;
        while (isset($this->seen[$candidate])) {
            $candidate = $base . '_' . ++$n;
        }
        $this->seen[$candidate] = 0;
        return $candidate;
    }
}
