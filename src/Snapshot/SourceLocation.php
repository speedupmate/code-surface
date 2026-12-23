<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

final class SourceLocation
{
    public function __construct(
        public readonly string $path,
        public readonly int $line,
        public readonly ?int $endLine = null,
    ) {
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        $out = ['path' => $this->path, 'line' => $this->line];
        if ($this->endLine !== null) {
            $out['end_line'] = $this->endLine;
        }
        return $out;
    }

    public static function compare(self $a, self $b): int
    {
        return strcmp($a->path, $b->path) ?: ($a->line <=> $b->line) ?: (($a->endLine ?? 0) <=> ($b->endLine ?? 0));
    }
}
