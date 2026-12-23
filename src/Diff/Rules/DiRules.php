<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `di` rules. Letters per usage: override, reference. */
final class DiRules extends RuleTable
{
    public const RULES = [
        'di.preference.added' => [],
        'di.preference.removed' => ['override' => 'b', 'reference' => 'b'],
        'di.preference.type-changed' => ['override' => 'p', 'reference' => 'p'],
        'di.plugin.added' => ['reference' => 'p'],
        'di.plugin.removed' => ['reference' => 'p'],
        'di.plugin.type-changed' => ['reference' => 'p'],
        'di.plugin.disabled-changed' => ['reference' => 'p'],
        'di.plugin.order-changed' => ['reference' => 'p'],
        'di.virtual-type.added' => [],
        'di.virtual-type.removed' => ['override' => 'b', 'reference' => 'b'],
        'di.virtual-type.type-changed' => ['override' => 'p', 'reference' => 'p'],
        'di.type.added' => [],
        'di.type.shared-changed' => ['override' => 'p', 'reference' => 'p'],
        'di.argument.added' => [],
        'di.argument.removed' => ['override' => 'p', 'reference' => 'p'],
        'di.argument.changed' => ['override' => 'p', 'reference' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        if ($type === 'type' && $change === ChangeType::Removed) {
            return $this->result([['di.type.shared-changed', null]], $type);
        }
        return $this->simple($change, "di.$type.added", "di.$type.removed", $type, $deltas, static fn (Delta $d): string => match (true) {
            $type === 'plugin' && $d->attribute() === 'type' => 'di.plugin.type-changed',
            $type === 'plugin' && $d->attribute() === 'disabled' => 'di.plugin.disabled-changed',
            $type === 'plugin' => 'di.plugin.order-changed',
            $type === 'argument' => 'di.argument.changed',
            $d->attribute() === 'shared' => 'di.type.shared-changed',
            default => "di.$type.type-changed",
        });
    }
}
