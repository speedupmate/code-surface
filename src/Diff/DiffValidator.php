<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Snapshot\StringCap;

/**
 * Checks a diff against the data format before it is written.
 */
final class DiffValidator
{
    public function __construct(private readonly ?RuleSet $rules = null)
    {
    }

    public function validate(DiffDocument $doc): void
    {
        $seen = [];
        foreach ($doc->items as $item) {
            if (isset($seen[$item->id()])) {
                throw InvalidDiff::for($item, 'duplicate (kind, key)');
            }
            $seen[$item->id()] = true;
            $this->item($item, $doc);
        }
        foreach ($doc->requires as $r) {
            if ($this->rules !== null && !$this->rules->has($r->rule)) {
                throw new InvalidDiff("package {$r->package}: unknown rule {$r->rule}");
            }
            $this->refs($r->docs, "package {$r->package}");
        }
        foreach ($doc->documentedOnly as $d) {
            if ($d->file === '' || $d->anchor === '' || $d->line < 1) {
                throw new InvalidDiff("documented_only entry without file, anchor or line");
            }
            if ($d->sectionVerdict !== null && !in_array($d->sectionVerdict, Coverage::VERDICTS, true)) {
                throw new InvalidDiff("documented_only entry with unknown section verdict {$d->sectionVerdict}");
            }
        }
    }

    private function item(DiffItem $item, DiffDocument $doc): void
    {
        $type = KeyGrammar::typeOf($item->kind, $item->key);
        if ($type === null) {
            throw InvalidDiff::for($item, 'key does not match the grammar of its kind');
        }
        $expect = match ($item->change) {
            ChangeType::Added => [false, true],
            ChangeType::Removed => [true, false],
            ChangeType::Changed => [true, true],
        };
        if ([$item->before !== null, $item->after !== null] !== $expect) {
            throw InvalidDiff::for($item, 'before/after presence does not match change ' . $item->change->value);
        }
        if ($item->change === ChangeType::Changed && $item->changes === []) {
            throw InvalidDiff::for($item, 'changed item without changes');
        }
        if ($item->change !== ChangeType::Changed && $item->changes !== []) {
            throw InvalidDiff::for($item, 'only changed items carry changes');
        }
        if ($item->impacts === [] || $item->rules === []) {
            throw InvalidDiff::for($item, 'item without impacts or rules');
        }
        foreach ($item->impacts as $usage => $sev) {
            $u = Usage::tryFrom((string) $usage);
            if ($u === null || !$sev instanceof Severity) {
                throw InvalidDiff::for($item, "invalid impact $usage");
            }
            if ($this->rules !== null && !in_array($u, $this->rules->usages($item->kind, $type), true)) {
                throw InvalidDiff::for($item, "usage $usage does not apply to {$item->kind->value} $type");
            }
        }
        $ruleIds = [...$item->rules, ...array_map(static fn (AttributeChange $c): string => $c->rule, $item->changes)];
        foreach ($ruleIds as $id) {
            if ($this->rules !== null && !$this->rules->has($id)) {
                throw InvalidDiff::for($item, "unknown rule $id");
            }
        }
        foreach ($item->changes as $c) {
            $this->strings($item, $c->before);
            $this->strings($item, $c->after);
        }
        $this->refs($item->docs, "[{$item->kind->value}] {$item->key}");
        $cov = $item->coverage;
        if ($cov !== null) {
            if ($doc->coverageLayer === null) {
                throw InvalidDiff::for($item, 'coverage on a diff without a coverage layer');
            }
            if ($item->severity() === Severity::Additive) {
                throw InvalidDiff::for($item, 'coverage on an additive item');
            }
            if (!in_array($cov->verdict, Coverage::VERDICTS, true)) {
                throw InvalidDiff::for($item, 'unknown verdict ' . $cov->verdict);
            }
            foreach ($cov->evidence as $e) {
                if (!in_array($e->type, Evidence::TYPES, true) || !in_array($e->provider, Evidence::providers(), true)) {
                    throw InvalidDiff::for($item, "invalid evidence {$e->type}/{$e->provider}");
                }
            }
            if ($cov->verdict === 'covered') {
                $deciding = array_filter($cov->evidence, static fn (Evidence $e): bool => in_array($e->type, Evidence::DECIDING_COVERED, true));
                if ($deciding === [] || $cov->provider === null) {
                    throw InvalidDiff::for($item, 'covered without deciding evidence or provider');
                }
            }
        }
    }

    /** @param list<DocRef> $refs */
    private function refs(array $refs, string $where): void
    {
        foreach ($refs as $r) {
            if ($r->file === '' || $r->anchor === '' || $r->line < 1) {
                throw new InvalidDiff("$where: doc ref without file, anchor or line");
            }
        }
    }

    private function strings(DiffItem $item, mixed $v): void
    {
        if (is_string($v) && StringCap::exceeds($v)) {
            throw InvalidDiff::for($item, 'change value over the string cap');
        }
        if (is_array($v)) {
            foreach ($v as $x) {
                $this->strings($item, $x);
            }
        }
        if ($v instanceof \CodeSurface\Snapshot\Obj) {
            $this->strings($item, $v->values);
        }
    }
}
