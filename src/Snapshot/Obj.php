<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Marks an attribute value as a JSON object, so an empty map encodes as {} and never as [].
 * Plain PHP arrays are lists when array_is_list() holds, objects otherwise.
 */
final class Obj
{
    /** @param array<string, mixed> $values */
    public function __construct(public readonly array $values = [])
    {
    }
}
