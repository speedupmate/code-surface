<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/**
 * diff.md, derived from diff.json only. No doc text, no timestamps.
 */
final class DiffMarkdownRenderer
{
    private const SEVERITY_ORDER = ['breaking', 'possibly-breaking', 'additive'];

    /** @param bool $sharedNotes also list documented-only entries of shared sources (hidden by default) */
    public function render(\stdClass $d, bool $sharedNotes = false): string
    {
        $o = [];
        $o[] = "# {$d->package->name} {$d->from->version} → {$d->to->version}";
        $o[] = '';
        $o[] = '| Field | Value |';
        $o[] = '|---|---|';
        $o[] = "| From | `{$d->from->version}` sha256 `" . substr($d->from->snapshot_sha256, 0, 16) . '` |';
        $o[] = "| To | `{$d->to->version}` sha256 `" . substr($d->to->snapshot_sha256, 0, 16) . '` |';
        $o[] = "| Generation | b{$d->builder_version} |";
        $o[] = "| Format / differ | {$d->diff_format_version} / {$d->differ_version} |";
        if ($d->docs !== null) {
            $o[] = $d->docs->commit === null
                ? '| Docs | upgrade notes missing (`notes sync`): no doc links; covered verdicts shown as unknown |'
                : "| Docs | commit `" . substr($d->docs->commit, 0, 12) . "`, index {$d->docs->index_version} |";
        }
        if ($d->coverage !== null) {
            $layers = [];
            foreach ($d->coverage->layer as $provider => $snap) {
                $layers[] = "$provider `{$snap->version}`";
            }
            $v = $d->coverage->verdicts;
            $o[] = '| Compat layer | ' . implode(', ', $layers) . " — covered {$v->covered}, not-covered {$v->{'not-covered'}}, unknown {$v->unknown} |";
        }
        $c = $d->counts;
        $o[] = "| Items | added {$c->added}, changed {$c->changed}, removed {$c->removed} — breaking {$c->by_severity->breaking}, possibly-breaking {$c->by_severity->{'possibly-breaking'}}, additive {$c->by_severity->additive} |";

        if ($d->package->requires !== []) {
            $o[] = '';
            $o[] = '## Package requirements';
            $o[] = '';
            foreach ($d->package->requires as $r) {
                $o[] = "- `{$r->package}` " . ($r->before ?? '—') . ' → ' . ($r->after ?? '—') . " **{$r->severity}** ({$r->rule})" . self::docs($r->docs);
            }
        }

        $groups = [];
        foreach ($d->items as $i) {
            $groups[$i->kind][$i->severity][] = $i;
        }
        ksort($groups, SORT_STRING);
        foreach ($groups as $kind => $bySev) {
            $o[] = '';
            $o[] = "## $kind";
            foreach (self::SEVERITY_ORDER as $sev) {
                if (!isset($bySev[$sev])) {
                    continue;
                }
                $o[] = '';
                $o[] = "### $sev (" . count($bySev[$sev]) . ')';
                $o[] = '';
                foreach ($bySev[$sev] as $i) {
                    $o[] = $this->line($i);
                }
            }
        }
        $dOnly = $d->docs === null ? [] : array_values(array_filter($d->docs->documented_only, static fn (\stdClass $x): bool => $sharedNotes || !($x->shared ?? false)));
        $hidden = $d->docs === null ? 0 : count($d->docs->documented_only) - count($dOnly);
        if ($dOnly !== [] || $hidden > 0) {
            $o[] = '';
            $o[] = '## Documented only';
            $o[] = '';
            if ($hidden > 0) {
                $o[] = "$hidden more entries come from notes shared with other packages and are hidden (`shared` in diff.json; show them with `diff --shared-notes`).";
                $o[] = '';
            }
            foreach ($dOnly as $x) {
                $o[] = "- {$x->file}#{$x->anchor} line {$x->line} (" . implode(' › ', $x->heading) . ')'
                    . ($x->spans !== [] ? ' — ' . implode(', ', array_map(static fn ($s) => "`$s`", $x->spans)) : '')
                    . ($x->section_verdict !== null ? " — section: {$x->section_verdict}" : '')
                    . (($x->shared ?? false) ? ' — shared note' : '');
            }
        }
        if ($d->unscanned !== []) {
            $o[] = '';
            $o[] = '## Not scanned on one side';
            $o[] = '';
            foreach ($d->unscanned as $u) {
                $o[] = "- `$u`";
            }
        }
        return implode("\n", $o) . "\n";
    }

    private function line(\stdClass $i): string
    {
        $loc = static fn (?\stdClass $side): string => $side === null ? '—' : $side->source[0]->path . ':' . $side->source[0]->line;
        $what = implode('; ', array_map(static fn ($c) => $c->path . ' ' . self::short($c->before) . ' → ' . self::short($c->after), $i->changes));
        $line = "- `{$i->key}` {$i->change}" . ($what !== '' ? ": $what" : '') . ' — ' . $loc($i->before) . ' → ' . $loc($i->after)
            . ' [' . implode(', ', $i->rules) . ']';
        if ($i->coverage !== null) {
            $ev = implode(', ', array_map(static fn ($e) => "{$e->type}/{$e->provider}", $i->coverage->evidence));
            $line .= " — **{$i->coverage->verdict}**" . ($i->coverage->provider !== null ? " by {$i->coverage->provider}" : '') . ($ev !== '' ? " ($ev)" : '');
        }
        return $line . self::docs($i->docs);
    }

    /** @param list<\stdClass> $docs */
    private static function docs(array $docs): string
    {
        if ($docs === []) {
            return '';
        }
        return ' — docs: ' . implode(', ', array_map(static fn ($r) => "{$r->file}#{$r->anchor}:{$r->line}", $docs));
    }

    private static function short(mixed $v): string
    {
        if ($v === null) {
            return '∅';
        }
        $s = is_string($v) ? $v : json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return mb_strlen((string) $s) > 80 ? mb_substr((string) $s, 0, 77) . '…' : (string) $s;
    }
}
