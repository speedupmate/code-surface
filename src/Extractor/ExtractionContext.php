<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\Item;

/**
 * What one extractor sees during a build: the tree, shared lazily created services, the items of its
 * declared dependencies, and its own diagnostics counter.
 */
final class ExtractionContext
{
    /**
     * @param \ArrayObject<string, object> $services shared between all extractors of one build
     * @param array<string, list<Item>> $itemsByExtractor items of extractors that already ran
     * @param list<string> $allowed ids this extractor declared in dependsOn()
     */
    public function __construct(
        public readonly PackageTree $tree,
        private readonly \ArrayObject $services,
        private readonly array $itemsByExtractor,
        private readonly array $allowed,
        public readonly Diagnostics $diagnostics,
    ) {
    }

    /**
     * Shared parse service, created on first use with this context as its only argument.
     *
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    public function service(string $class): object
    {
        if (!isset($this->services[$class])) {
            $this->services[$class] = new $class($this);
        }
        /** @var T */
        return $this->services[$class];
    }

    /** @return list<Item> */
    public function items(string $extractorId): array
    {
        if (!in_array($extractorId, $this->allowed, true)) {
            throw new \LogicException("Extractor items of '$extractorId' were read without declaring it in dependsOn()");
        }
        return $this->itemsByExtractor[$extractorId] ?? [];
    }
}
