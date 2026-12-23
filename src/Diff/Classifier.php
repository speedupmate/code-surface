<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Kind;

interface Classifier extends RuleSet
{
    /**
     * @param array<string, mixed>|null $before attributes as associative arrays
     * @param array<string, mixed>|null $after
     * @param list<Delta> $deltas
     */
    public function classify(Kind $kind, string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification;

    public function packageRequire(string $package, ?string $before, ?string $after): PackageRequireChange;
}
