<?php

declare(strict_types=1);

namespace CodeSurface\Extractor;

use CodeSurface\Snapshot\Obj;

/**
 * Counters only, never messages with content.
 */
final class Diagnostics
{
    /** @var array<string, int> */
    private array $counters = [];

    public function increment(string $name, int $by = 1): void
    {
        $this->counters[$name] = ($this->counters[$name] ?? 0) + $by;
    }

    public function get(string $name): int
    {
        return $this->counters[$name] ?? 0;
    }

    /** @return array<string, int> sorted by name */
    public function toArray(): array
    {
        $c = $this->counters;
        ksort($c, SORT_STRING);
        return $c;
    }

    public function toObj(): Obj
    {
        return new Obj($this->toArray());
    }
}
