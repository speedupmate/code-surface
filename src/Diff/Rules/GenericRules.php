<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\DiffContext;

/** Fallback for kinds without specific rules: added additive, removed breaking, changed possibly-breaking. */
final class GenericRules extends RuleTable
{
    /** @param list<string> $usages */
    public function __construct(private readonly string $kind, private readonly array $usageNames)
    {
    }

    public function ruleIds(): array
    {
        return ["{$this->kind}.generic.added", "{$this->kind}.generic.changed", "{$this->kind}.generic.removed"];
    }

    public function usages(string $type): array
    {
        return self::u(...$this->usageNames);
    }

    protected function impacts(string $rule, string $type): array
    {
        $letter = str_ends_with($rule, '.removed') ? 'b' : (str_ends_with($rule, '.changed') ? 'p' : 'a');
        $out = [];
        foreach ($this->usages($type) as $u) {
            $out[$u->value] = match ($letter) {
                'b' => \CodeSurface\Diff\Severity::Breaking,
                'p' => \CodeSurface\Diff\Severity::PossiblyBreaking,
                default => \CodeSurface\Diff\Severity::Additive,
            };
        }
        return $out;
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "{$this->kind}.generic.added", "{$this->kind}.generic.removed", $type, $deltas, fn () => "{$this->kind}.generic.changed");
    }
}
