<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `db-schema` rules. Letters per usage: reference (queries and foreign keys), override (an extension that extends the table). */
final class DbSchemaRules extends RuleTable
{
    public const RULES = [
        'db-schema.table.added' => [],
        'db-schema.table.removed' => ['override' => 'b', 'reference' => 'b'],
        'db-schema.table.changed' => ['override' => 'p', 'reference' => 'p'],
        'db-schema.column.added' => [],
        'db-schema.column.removed' => ['override' => 'b', 'reference' => 'b'],
        'db-schema.column.changed' => ['override' => 'p', 'reference' => 'p'],
        'db-schema.constraint.added' => ['override' => 'p', 'reference' => 'p'],
        'db-schema.constraint.removed' => ['override' => 'p'],
        'db-schema.constraint.changed' => ['override' => 'p', 'reference' => 'p'],
        'db-schema.index.added' => [],
        'db-schema.index.removed' => ['override' => 'p'],
        'db-schema.index.changed' => [],
        'db-schema.comment-changed' => [],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "db-schema.$type.added", "db-schema.$type.removed", $type, $deltas,
            static fn (Delta $d): string => $d->attribute() === 'comment' ? 'db-schema.comment-changed' : "db-schema.$type.changed");
    }
}
