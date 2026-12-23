<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Package\PackageTree;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Snapshot\Kind;

/**
 * Stands in for the reader of a kind whose rule pack is not installed. It finds nothing, which is right for every
 * package without the kind's file; for a package that has it, the build fails instead of writing data without it.
 */
final class AbsentPackExtractor implements Extractor
{
    public function __construct(private readonly Kind $kind, private readonly string $file, private readonly string $pack)
    {
    }

    public function id(): string
    {
        return $this->kind->value;
    }

    public function kind(): Kind
    {
        return $this->kind;
    }

    public function version(): int
    {
        return BuilderVersion::map()[BuilderVersion::CURRENT][$this->kind->value];
    }

    public function dependsOn(): array
    {
        return [];
    }

    public function extract(PackageTree $tree, ExtractionContext $context): iterable
    {
        foreach ($context->service(XmlService::class)->moduleFiles('~^' . preg_quote($this->file, '~') . '$~') as $file) {
            throw new \RuntimeException("Building {$tree->metadata->name} needs the {$this->pack} rule pack (setting packs): $file");
        }
        return [];
    }
}
