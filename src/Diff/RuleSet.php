<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Kind;

/** Severity rule table; the validator and the differ consult it. */
interface RuleSet
{
    public function has(string $ruleId): bool;

    /** @return list<Usage> usages that apply to an item type of a kind */
    public function usages(Kind $kind, string $itemType): array;
}
