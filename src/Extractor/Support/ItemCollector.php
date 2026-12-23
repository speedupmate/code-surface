<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Support;

use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SourceLocation;

/**
 * Collects items of one extractor by key, merging source locations of repeated keys.
 */
final class ItemCollector
{
    /** @var array<string, array{attrs: array<string, mixed>, sources: list<SourceLocation>}> */
    private array $items = [];

    public function __construct(private readonly Kind $kind, private readonly ExtractorRef $ref)
    {
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }

    /** @param array<string, mixed> $attributes */
    public function set(string $key, array $attributes, SourceLocation ...$sources): void
    {
        $this->items[$key] = ['attrs' => $attributes, 'sources' => array_values($sources)];
    }

    /** @return array<string, mixed>|null */
    public function attributes(string $key): ?array
    {
        return $this->items[$key]['attrs'] ?? null;
    }

    public function addSource(string $key, SourceLocation ...$sources): void
    {
        array_push($this->items[$key]['sources'], ...$sources);
    }

    /** @param array<string, mixed> $attributes */
    public function replaceAttributes(string $key, array $attributes): void
    {
        $this->items[$key]['attrs'] = $attributes;
    }

    /** @return list<Item> */
    public function items(): array
    {
        $out = [];
        foreach ($this->items as $key => $data) {
            $out[] = new Item($this->kind, $key, $data['attrs'], $data['sources'], $this->ref);
        }
        return $out;
    }
}
