<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\DiffContext;

/** `magento-events` rules. Letters per usage: listen, reference. */
final class MagentoEventsRules extends RuleTable
{
    public const RULES = [
        'magento-events.dispatch.added' => [],
        'magento-events.dispatch.removed' => ['listen' => 'b'],
        'magento-events.dispatch.dispatchers-changed' => ['listen' => 'p'],
        'magento-events.observer.added' => [],
        'magento-events.observer.removed' => ['reference' => 'b'],
        'magento-events.observer.changed' => ['reference' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('listen', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "magento-events.$type.added", "magento-events.$type.removed", $type, $deltas,
            static fn (): string => $type === 'dispatch' ? 'magento-events.dispatch.dispatchers-changed' : 'magento-events.observer.changed');
    }
}
