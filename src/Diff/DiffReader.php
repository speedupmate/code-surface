<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\Obj;

/** Rebuilds a DiffDocument from diff.json (used by round-trip tests and later phases). */
final class DiffReader
{
    public static function fromJson(string $json): DiffDocument
    {
        $d = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $doc = new DiffDocument($d->package->name, $d->builder_version, $d->differ_version, (array) $d->from, (array) $d->to);
        foreach ($d->items as $i) {
            $side = static fn ($s): ?array => $s === null ? null : [
                'attributes' => self::obj($s->attributes),
                'source' => array_map(static fn ($l) => new Obj((array) $l), $s->source),
                'inherited_from' => $s->inherited_from,
            ];
            $item = new DiffItem(
                Kind::from($i->kind),
                $i->key,
                ChangeType::from($i->change),
                $side($i->before),
                $side($i->after),
                array_map(static fn ($c) => new AttributeChange($c->path, self::val($c->before), self::val($c->after), $c->rule), $i->changes),
                array_map(static fn (string $s) => Severity::from($s), (array) $i->impacts),
                $i->related,
                $i->rules,
            );
            $item->docs = array_map(self::ref(...), $i->docs);
            if ($i->coverage !== null) {
                $item->coverage = new Coverage(
                    $i->coverage->verdict,
                    $i->coverage->reason,
                    array_map(static fn ($e) => new Evidence($e->type, $e->provider, $e->ref, $e->detail), $i->coverage->evidence),
                    $i->coverage->provider,
                );
            }
            $doc->items[] = $item;
        }
        foreach ($d->package->requires as $r) {
            $p = new PackageRequireChange($r->package, $r->before, $r->after, ChangeType::from($r->change), Severity::from($r->severity), $r->rule);
            $p->docs = array_map(self::ref(...), $r->docs);
            $doc->requires[] = $p;
        }
        if ($d->docs !== null) {
            $doc->docs = ['commit' => $d->docs->commit, 'index_version' => $d->docs->index_version, 'diagnostics' => (array) $d->docs->diagnostics];
            foreach ($d->docs->documented_only as $o) {
                $doc->documentedOnly[] = new DocumentedOnly($o->file, $o->heading, $o->anchor, $o->line, $o->spans, $o->section_verdict, (bool) ($o->shared ?? false));
            }
        }
        if ($d->coverage !== null) {
            $doc->coverageLayer = array_map(static fn ($s) => (array) $s, (array) $d->coverage->layer);
            $doc->coverageUnresolved = $d->coverage->unresolved ?? null;
        }
        $doc->unscanned = $d->unscanned;
        return $doc;
    }

    private static function ref(\stdClass $r): DocRef
    {
        return new DocRef($r->file, $r->heading, $r->anchor, $r->line, $r->span);
    }

    private static function obj(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            return new Obj(array_map(self::obj(...), get_object_vars($v)));
        }
        return is_array($v) ? array_map(self::obj(...), $v) : $v;
    }

    private static function val(mixed $v): mixed
    {
        return self::obj($v);
    }
}
