<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `acl` rules. Letters per usage: reference (a permission an extension asks for or puts its own under), override (one it declares again). */
final class AclRules extends RuleTable
{
    public const RULES = [
        'acl.resource.added' => [],
        'acl.resource.removed' => ['override' => 'b', 'reference' => 'b'],
        'acl.resource.changed' => ['override' => 'p', 'reference' => 'p'],
        'acl.resource.title-changed' => [],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "acl.$type.added", "acl.$type.removed", $type, $deltas, static fn (Delta $d): string => match ($d->attribute()) {
            'title' => "acl.$type.title-changed",
            default => "acl.$type.changed",
        });
    }
}
