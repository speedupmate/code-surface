<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;

final class PackageRequireChange
{
    /** @var list<DocRef> */
    public array $docs = [];

    public function __construct(
        public readonly string $package,
        public readonly ?string $before,
        public readonly ?string $after,
        public readonly ChangeType $change,
        public readonly Severity $severity,
        public readonly string $rule,
    ) {
    }

    public function toObj(): Obj
    {
        $docs = $this->docs;
        usort($docs, static fn (DocRef $a, DocRef $b): int => strcmp($a->sortKey(), $b->sortKey()));
        return new Obj([
            'after' => $this->after, 'before' => $this->before, 'change' => $this->change->value,
            'docs' => array_map(static fn (DocRef $d): Obj => $d->toObj(), $docs),
            'package' => $this->package, 'rule' => $this->rule, 'severity' => $this->severity->value,
        ]);
    }
}
