<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

final class Classification
{
    /**
     * @param list<AttributeChange> $changes
     * @param array<string, Severity> $impacts
     * @param list<string> $rules
     */
    public function __construct(public readonly array $changes, public readonly array $impacts, public readonly array $rules)
    {
    }
}
