<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;

/** Emits one di preference per selected file; used to test the harness and the pipeline. */
class DummyExtractor implements Extractor
{
    /** @param list<string> $deps */
    public function __construct(
        private readonly string $id = 'dummy',
        private readonly array $deps = [],
        private readonly bool $invalid = false,
        private readonly int $version = 1,
    ) {
    }

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): Kind
    {
        return Kind::di();
    }

    public function version(): int
    {
        return $this->version;
    }

    public function dependsOn(): array
    {
        return $this->deps;
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        foreach ($this->deps as $dep) {
            $context->items($dep);
        }
        foreach ($tree->files as $f) {
            $context->diagnostics->increment('files');
            yield new Item(
                Kind::di(),
                'preference:global/' . $this->id . '_' . str_replace(['/', '.'], '_', $f),
                $this->invalid ? ['type' => 'X', 'oops' => true] : ['type' => $f],
                [new SourceLocation($f, 1)],
                new ExtractorRef($this->id, $this->version),
            );
        }
    }
}
