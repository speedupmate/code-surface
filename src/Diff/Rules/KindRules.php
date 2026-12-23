<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;
use CodeSurface\Diff\Usage;

interface KindRules
{
    /** @return list<Usage> */
    public function usages(string $type): array;

    /** @return list<string> every rule id this class can emit */
    public function ruleIds(): array;

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param list<Delta> $deltas
     */
    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification;
}
