<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\AttributeChange;
use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;
use CodeSurface\Diff\Severity;
use CodeSurface\Diff\Usage;

/**
 * Base for table-driven kind rules: RULES maps rule id => [usage => severity letter]
 * (a = additive, p = possibly-breaking, b = breaking). Subclasses decide which rule applies.
 */
abstract class RuleTable implements KindRules
{
    /** @var array<string, array<string, string>> */
    public const RULES = [];

    public function ruleIds(): array
    {
        $ids = array_keys(static::RULES);
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** @return array<string, Severity> */
    protected function impacts(string $rule, string $type): array
    {
        if (!isset(static::RULES[$rule])) {
            throw new \LogicException("Unknown rule $rule");
        }
        $out = [];
        foreach ($this->usages($type) as $u) {
            $letter = static::RULES[$rule][$u->value] ?? 'a';
            $out[$u->value] = match ($letter) {
                'b' => Severity::Breaking,
                'p' => Severity::PossiblyBreaking,
                default => Severity::Additive,
            };
        }
        return $out;
    }

    /**
     * Combines rules: impacts are the max per usage.
     *
     * @param list<array{0: string, 1: ?Delta}> $applied rule id and the delta it classified (null for added/removed)
     */
    protected function result(array $applied, string $type): Classification
    {
        $impacts = [];
        $changes = [];
        $rules = [];
        foreach ($applied as [$rule, $delta]) {
            $rules[] = $rule;
            foreach ($this->impacts($rule, $type) as $u => $s) {
                $impacts[$u] = isset($impacts[$u]) ? Severity::max($impacts[$u], $s) : $s;
            }
            if ($delta !== null) {
                $changes[] = new AttributeChange($delta->path, self::value($delta, true), self::value($delta, false), $rule);
            }
        }
        if ($impacts === []) {
            foreach ($this->usages($type) as $u) {
                $impacts[$u->value] = Severity::Additive;
            }
        }
        return new Classification($changes, $impacts, array_values(array_unique($rules)));
    }

    private static function value(Delta $d, bool $before): mixed
    {
        if ($d->type === 'set') {
            return $before ? null : new \CodeSurface\Snapshot\Obj(['added' => $d->after, 'removed' => $d->before]);
        }
        return self::obj($before ? $d->before : $d->after);
    }

    private static function obj(mixed $v): mixed
    {
        if (is_array($v) && $v !== [] && !array_is_list($v)) {
            return new \CodeSurface\Snapshot\Obj(array_map(self::obj(...), $v));
        }
        return is_array($v) ? array_map(self::obj(...), $v) : $v;
    }

    /** Generic classification: added/removed/changed rule per item type. */
    protected function simple(ChangeType $change, string $added, string $removed, string $type, array $deltas, callable $forDelta): Classification
    {
        if ($change === ChangeType::Added) {
            return $this->result([[$added, null]], $type);
        }
        if ($change === ChangeType::Removed) {
            return $this->result([[$removed, null]], $type);
        }
        $applied = [];
        foreach ($deltas as $d) {
            $applied[] = [$forDelta($d), $d];
        }
        return $this->result($applied, $type);
    }

    /** @param list<string> $names @return list<Usage> */
    protected static function u(string ...$names): array
    {
        return array_map(static fn (string $n): Usage => Usage::from($n), $names);
    }
}
