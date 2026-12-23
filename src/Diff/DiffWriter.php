<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/**
 * Writes diff.json and diff.md atomically into a folder that does not hold a diff yet.
 */
final class DiffWriter
{
    public function __construct(private readonly ?RuleSet $rules = null)
    {
    }

    /** @return array{json: string, md: string} */
    public function write(string $dir, DiffDocument $doc): array
    {
        (new DiffValidator($this->rules))->validate($doc);
        $json = $doc->encodeCompact();
        $md = (new DiffMarkdownRenderer())->render(json_decode($json, false, 512, JSON_THROW_ON_ERROR));
        if (file_exists("$dir/diff.json") || file_exists("$dir/diff.md")) {
            throw new DiffExists("A diff already exists in $dir; diffs are never overwritten (use --out to compare).");
        }
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        self::atomic("$dir/diff.json", $json);
        self::atomic("$dir/diff.md", $md);
        return ['json' => "$dir/diff.json", 'md' => "$dir/diff.md"];
    }

    private static function atomic(string $path, string $content): void
    {
        $tmp = dirname($path) . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $path");
        }
    }
}
