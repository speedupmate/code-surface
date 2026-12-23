<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\StringCap;

/** Link to a documentation entry: never its text. */
final class DocRef
{
    /** @param list<string> $heading */
    public function __construct(
        public readonly string $file,
        public readonly array $heading,
        public readonly string $anchor,
        public readonly int $line,
        public readonly string $span,
    ) {
    }

    public function toObj(): Obj
    {
        return new Obj(['anchor' => $this->anchor, 'file' => $this->file, 'heading' => $this->heading, 'line' => $this->line, 'span' => StringCap::apply($this->span)]);
    }

    public function sortKey(): string
    {
        return sprintf('%s|%08d|%s', $this->file, $this->line, $this->span);
    }
}
