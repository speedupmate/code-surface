<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `routes` rules. Letters per usage: reference (URLs to the route), override (modules added to it). */
final class RoutesRules extends RuleTable
{
    public const RULES = [
        'routes.route.added' => ['reference' => 'a', 'override' => 'a'],
        'routes.route.removed' => ['reference' => 'b', 'override' => 'b'],
        'routes.route.id-changed' => ['reference' => 'p', 'override' => 'b'],
        'routes.route.router-changed' => ['reference' => 'p', 'override' => 'p'],
        'routes.route.modules-changed' => ['reference' => 'a', 'override' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('reference', 'override');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        return $this->simple($change, 'routes.route.added', 'routes.route.removed', $type, $deltas, static fn (Delta $d): string => match ($d->attribute()) {
            'id' => 'routes.route.id-changed',
            'router' => 'routes.route.router-changed',
            default => 'routes.route.modules-changed',
        });
    }
}
