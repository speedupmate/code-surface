<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;

final class DocumentedOnly
{
    /** @param list<string> $heading @param list<string> $spans */
    public function __construct(
        public readonly string $file,
        public readonly array $heading,
        public readonly string $anchor,
        public readonly int $line,
        public readonly array $spans,
        public readonly ?string $sectionVerdict = null,
        /** From a source shared by several packages (config/docs.php `shared`); hidden by default. */
        public readonly bool $shared = false,
    ) {
    }

    public function toObj(): Obj
    {
        $spans = array_values(array_unique($this->spans));
        sort($spans, SORT_STRING);
        $fields = ['anchor' => $this->anchor, 'file' => $this->file, 'heading' => $this->heading, 'line' => $this->line, 'section_verdict' => $this->sectionVerdict, 'spans' => $spans];
        if ($this->shared) {
            $fields['shared'] = true; // only when set, so diffs without shared sources keep their bytes
        }
        return new Obj($fields);
    }

    public function sortKey(): string
    {
        return sprintf('%s|%08d', $this->file, $this->line);
    }
}
