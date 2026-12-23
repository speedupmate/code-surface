<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;

/**
 * Reads one kind of surface item from a package. Extractors are pure: same tree in, same items out.
 */
interface Extractor
{
    public function id(): string;

    public function kind(): Kind;

    /** Bump on any output change for the same input (and bump the builder version with it). */
    public function version(): int;

    /** @return list<string> extractor ids whose items this extractor reads */
    public function dependsOn(): array;

    /** @return iterable<Item> */
    public function extract(PackageTree $tree, ExtractionContext $context): iterable;
}
