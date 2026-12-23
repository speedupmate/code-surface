<?php

declare(strict_types=1);

namespace CodeSurface\Build;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\InvalidItem;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\ItemValidator;

/**
 * Runs ordered extractors over one tree with shared services, validating every item.
 */
final class ExtractorRunner
{
    public function __construct(private readonly ItemValidator $validator = new ItemValidator())
    {
    }

    /** @param list<Extractor> $ordered as returned by ExtractorRegistry::ordered() */
    public function run(PackageTree $tree, array $ordered): RunResult
    {
        $services = new \ArrayObject();
        $items = [];
        $diagnostics = [];
        $fileSet = $tree->fileSet();
        foreach ($ordered as $extractor) {
            $diag = new Diagnostics();
            $context = new ExtractionContext($tree, $services, $items, $extractor->dependsOn(), $diag);
            $produced = [];
            foreach ($extractor->extract($tree, $context) as $item) {
                if ($item->kind !== $extractor->kind()) {
                    throw InvalidItem::for($item, "produced by extractor '{$extractor->id()}' of kind {$extractor->kind()->value}");
                }
                if ($item->extractor->id !== $extractor->id() || $item->extractor->version !== $extractor->version()) {
                    throw InvalidItem::for($item, 'extractor reference does not match the extractor that produced it');
                }
                $this->validator->validate($item, $fileSet);
                $produced[] = $item;
            }
            $this->validator->assertUnique($produced);
            usort($produced, Item::compare(...));
            $items[$extractor->id()] = $produced;
            $diagnostics[$extractor->id()] = $diag;
        }
        return new RunResult($items, $diagnostics);
    }
}
