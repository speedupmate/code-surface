<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `graphql` rules. Letters per usage: reference (types and fields a schema or client uses), override (fields and types an extension declares again). */
final class GraphQlRules extends RuleTable
{
    public const RULES = [
        'graphql.type.added' => [],
        'graphql.type.removed' => ['override' => 'b', 'reference' => 'b'],
        'graphql.type.changed' => ['override' => 'p', 'reference' => 'p'],
        'graphql.type.deprecated-changed' => [],
        'graphql.field.added' => [],
        'graphql.field.removed' => ['override' => 'b', 'reference' => 'b'],
        'graphql.field.changed' => ['override' => 'p', 'reference' => 'p'],
        'graphql.field.deprecated-changed' => [],
        'graphql.value.added' => [],
        'graphql.value.removed' => ['override' => 'b', 'reference' => 'b'],
        'graphql.value.deprecated-changed' => [],
        'graphql.type.resolver-changed' => ['override' => 'p'],
        'graphql.field.resolver-changed' => ['override' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "graphql.$type.added", "graphql.$type.removed", $type, $deltas, static fn (Delta $d): string => match ($d->attribute()) {
            'deprecated' => "graphql.$type.deprecated-changed",
            'resolver', 'cache_identity' => "graphql.$type.resolver-changed",
            default => "graphql.$type.changed",
        });
    }
}
