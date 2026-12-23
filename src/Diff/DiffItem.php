<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\Obj;

/**
 * One item of a diff. `before`/`after` are snapshot item sides:
 * array{attributes: array<string, mixed>, source: list<array<string, mixed>>, inherited_from: ?string}.
 */
final class DiffItem
{
    /** @var list<DocRef> */
    public array $docs = [];
    public ?Coverage $coverage = null;

    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     * @param list<AttributeChange> $changes
     * @param array<string, Severity> $impacts usage value => severity
     * @param list<string> $related
     * @param list<string> $rules every rule id applied (also for added/removed items)
     */
    public function __construct(
        public readonly Kind $kind,
        public readonly string $key,
        public readonly ChangeType $change,
        public readonly ?array $before,
        public readonly ?array $after,
        public array $changes,
        public array $impacts,
        public array $related = [],
        public array $rules = [],
    ) {
    }

    public function severity(): Severity
    {
        return Severity::max(...array_values($this->impacts));
    }

    public function id(): string
    {
        return $this->kind->value . "\0" . $this->key;
    }

    public function toArray(): array
    {
        $side = static fn (?array $s): ?Obj => $s === null ? null : new Obj([
            'attributes' => $s['attributes'] instanceof Obj || $s['attributes'] instanceof \stdClass ? $s['attributes'] : new Obj($s['attributes']),
            'inherited_from' => $s['inherited_from'] ?? null,
            'source' => array_map(static fn ($l) => $l instanceof Obj || $l instanceof \stdClass ? $l : new Obj($l), $s['source']),
        ]);
        $changes = $this->changes;
        usort($changes, static fn (AttributeChange $a, AttributeChange $b): int => strcmp($a->path, $b->path) ?: strcmp($a->rule, $b->rule));
        $docs = $this->docs;
        usort($docs, static fn (DocRef $a, DocRef $b): int => strcmp($a->sortKey(), $b->sortKey()));
        $impacts = array_map(static fn (Severity $s): string => $s->value, $this->impacts);
        ksort($impacts, SORT_STRING);
        $related = array_values(array_unique($this->related));
        sort($related, SORT_STRING);
        return [
            'after' => $side($this->after),
            'before' => $side($this->before),
            'change' => $this->change->value,
            'changes' => array_map(static fn (AttributeChange $c): Obj => $c->toObj(), $changes),
            'coverage' => $this->coverage?->toObj(),
            'docs' => array_map(static fn (DocRef $d): Obj => $d->toObj(), $docs),
            'impacts' => new Obj($impacts),
            'key' => $this->key,
            'kind' => $this->kind->value,
            'related' => $related,
            'rules' => self::set($this->rules),
            'severity' => $this->severity()->value,
        ];
    }

    /** @param list<string> $v @return list<string> */
    private static function set(array $v): array
    {
        $v = array_values(array_unique($v));
        sort($v, SORT_STRING);
        return $v;
    }

    public static function compare(self $a, self $b): int
    {
        return strcmp($a->kind->value, $b->kind->value) ?: strcmp($a->key, $b->key);
    }
}
