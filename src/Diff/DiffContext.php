<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/** Read access to both snapshots for rules that need other items (e.g. is the class an interface?). */
final class DiffContext
{
    /**
     * @param array<string, array<string, mixed>> $from kind|key => item (associative)
     * @param array<string, array<string, mixed>> $to
     */
    public function __construct(public readonly array $from, public readonly array $to)
    {
    }

    /** @return array<string, mixed>|null */
    public function item(string $side, string $kind, string $key): ?array
    {
        return ($side === 'from' ? $this->from : $this->to)["$kind|$key"] ?? null;
    }
}
