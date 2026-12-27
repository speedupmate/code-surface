<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `queue` rules. Letters per usage: reference (a topic an extension publishes to or binds), override (an entry it declares again). */
final class QueueRules extends RuleTable
{
    public const RULES = [
        'queue.topic.added' => [],
        'queue.topic.removed' => ['override' => 'b', 'reference' => 'b'],
        'queue.topic.changed' => ['override' => 'p', 'reference' => 'p'],
        'queue.consumer.added' => [],
        'queue.consumer.removed' => ['override' => 'b', 'reference' => 'b'],
        'queue.consumer.changed' => ['override' => 'p', 'reference' => 'p'],
        'queue.publisher.added' => [],
        'queue.publisher.removed' => ['override' => 'b', 'reference' => 'b'],
        'queue.publisher.changed' => ['override' => 'p', 'reference' => 'p'],
        'queue.binding.added' => [],
        'queue.binding.removed' => ['override' => 'b', 'reference' => 'b'],
        'queue.binding.changed' => ['override' => 'p', 'reference' => 'p'],
        'queue.broker.added' => [],
        'queue.broker.removed' => ['override' => 'b', 'reference' => 'b'],
        'queue.broker.changed' => ['override' => 'p', 'reference' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "queue.$type.added", "queue.$type.removed", $type, $deltas, static fn (Delta $d): string => "queue.$type.changed");
    }
}
