<?php

declare(strict_types=1);

namespace CodeSurface\Build;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Snapshot\Item;

final class RunResult
{
    /**
     * @param array<string, list<Item>> $itemsByExtractor
     * @param array<string, Diagnostics> $diagnostics
     */
    public function __construct(public readonly array $itemsByExtractor, public readonly array $diagnostics)
    {
    }

    /** @return list<Item> all items, sorted by kind and key */
    public function allItems(): array
    {
        $all = array_merge([], ...array_values($this->itemsByExtractor));
        usort($all, Item::compare(...));
        return $all;
    }
}
