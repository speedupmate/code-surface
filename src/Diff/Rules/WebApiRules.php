<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `webapi` rules. Letters per usage: reference (a request to the endpoint), override (an endpoint an extension declares again). */
final class WebApiRules extends RuleTable
{
    public const RULES = [
        'webapi.rest.added' => [],
        'webapi.rest.removed' => ['override' => 'b', 'reference' => 'b'],
        'webapi.rest.service-changed' => ['override' => 'p', 'reference' => 'p'],
        'webapi.rest.resources-changed' => ['override' => 'p', 'reference' => 'p'],
        'webapi.rest.changed' => ['override' => 'p', 'reference' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, "webapi.$type.added", "webapi.$type.removed", $type, $deltas, static fn (Delta $d): string => match ($d->attribute()) {
            'class', 'method' => "webapi.$type.service-changed",
            'resources' => "webapi.$type.resources-changed",
            default => "webapi.$type.changed",
        });
    }
}
