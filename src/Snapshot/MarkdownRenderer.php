<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Human-readable view derived only from the decoded surface.json.
 */
final class MarkdownRenderer
{
    public const MAX_PER_TYPE = 2000;

    public function __construct(private readonly int $maxPerType = self::MAX_PER_TYPE)
    {
    }

    public function render(\stdClass $s): string
    {
        $out = [];
        $out[] = '# ' . $s->package->name . ' ' . $s->package->version;
        $out[] = '';
        $out[] = '| Field | Value |';
        $out[] = '|---|---|';
        $rows = [
            'Source' => $s->source->type . ' `' . $s->source->ref . '`',
            'Commit' => '`' . $s->source->commit . '`',
            'Tree' => '`' . $s->source->tree . '`',
            'Format version' => (string) $s->format_version,
            'Builder version' => (string) $s->builder_version,
            'Extractors' => self::pairs($s->extractors),
            'Modules' => implode(', ', array_map(static fn ($m) => '`' . $m->name . '` (' . ($m->path === '' ? '.' : $m->path) . ')', $s->package->modules)),
            'Requires' => implode(', ', array_map(static fn ($k, $v) => '`' . $k . ' ' . $v . '`', array_keys((array) $s->package->requires), (array) $s->package->requires)),
            'Excludes' => implode(', ', array_map(static fn ($e) => '`' . $e . '`', $s->selection->excludes)),
            'Files' => self::pairs($s->selection->files),
        ];
        foreach ($rows as $k => $v) {
            $out[] = '| ' . $k . ' | ' . self::cell($v) . ' |';
        }
        $out[] = '';
        $out[] = '| Kind | Items | Diagnostics |';
        $out[] = '|---|---|---|';
        foreach ((array) $s->counts as $kind => $count) {
            $diag = isset($s->diagnostics->{$kind}) ? self::pairs($s->diagnostics->{$kind}) : '';
            $out[] = '| ' . $kind . ' | ' . $count . ' | ' . self::cell($diag) . ' |';
        }

        $grouped = [];
        foreach ($s->items as $item) {
            $type = KeyGrammar::typeOf(Kind::from($item->kind), $item->key) ?? 'unknown';
            $grouped[$item->kind][$type][] = $item;
        }
        ksort($grouped, SORT_STRING);
        foreach ($grouped as $kind => $types) {
            ksort($types, SORT_STRING);
            $out[] = '';
            $out[] = '## ' . $kind;
            foreach ($types as $type => $items) {
                $out[] = '';
                $out[] = '### ' . $type . ' (' . count($items) . ')';
                $out[] = '';
                foreach (array_slice($items, 0, $this->maxPerType) as $item) {
                    $out[] = $this->line($item, $type);
                }
                if (count($items) > $this->maxPerType) {
                    $out[] = '- … ' . (count($items) - $this->maxPerType) . ' more, see surface.json';
                }
            }
        }
        return implode("\n", $out) . "\n";
    }

    private function line(\stdClass $item, string $type): string
    {
        $name = substr($item->key, strpos($item->key, ':') + 1);
        if ($type === 'unknown') {
            $name = $item->key;
        }
        $a = $item->attributes;
        $summary = isset($a->params) && property_exists($a, 'return_type')
            ? self::signature($name, $a)
            : self::summary($a);
        $loc = $item->source[0]->path . ':' . $item->source[0]->line;
        $more = count($item->source) > 1 ? ' (+' . (($item->source_truncated ?? count($item->source)) - 1) . ')' : '';
        return '- `' . $name . '`' . ($summary === '' ? '' : ' ' . $summary) . ' — ' . $loc . $more;
    }

    private static function signature(string $name, \stdClass $a): string
    {
        $params = array_map(static function (\stdClass $p): string {
            $s = ($p->promoted !== null ? $p->promoted . ' ' : '') . ($p->type !== null ? self::typeText($p->type) . ' ' : '')
                . ($p->by_ref ? '&' : '') . ($p->variadic ? '...' : '') . '$' . $p->name;
            return $p->default !== null ? $s . ' = ' . $p->default : $s;
        }, $a->params);
        $mods = [];
        foreach (['abstract', 'final', 'static'] as $m) {
            if (!empty($a->{$m})) {
                $mods[] = $m;
            }
        }
        if (isset($a->visibility)) {
            array_unshift($mods, $a->visibility);
        }
        $short = str_contains($name, '::') ? substr($name, strrpos($name, '::') + 2) : $name;
        $sig = '`' . ltrim(implode(' ', $mods) . ' ' . $short . '(' . implode(', ', $params) . ')' . ($a->return_type !== null ? ': ' . self::typeText($a->return_type) : '')) . '`';
        $rest = [];
        foreach (['declared_in', 'deprecated', 'api', 'php_attributes'] as $k) {
            if (isset($a->{$k}) && $a->{$k} !== false && $a->{$k} !== []) {
                $rest[] = $k . '=' . self::value($a->{$k});
            }
        }
        return $sig . ($rest === [] ? '' : ' ' . implode(', ', $rest));
    }

    private static function summary(\stdClass $a): string
    {
        $parts = [];
        foreach (get_object_vars($a) as $k => $v) {
            if ($v === null || $v === false || $v === [] || ($v instanceof \stdClass && get_object_vars($v) === [])) {
                continue;
            }
            $parts[] = $k . '=' . self::value($v);
        }
        return implode(', ', $parts);
    }

    /** A type attribute: a string, or a long native type as the list of its union members (php-api 5). */
    private static function typeText(mixed $t): string
    {
        return is_array($t) ? implode('|', array_map('strval', $t)) : (string) $t;
    }

    private static function value(mixed $v): string
    {
        if ($v === true) {
            return 'true';
        }
        if (is_array($v)) {
            return '[' . implode(', ', array_map(self::value(...), $v)) . ']';
        }
        if ($v instanceof \stdClass) {
            $p = [];
            foreach (get_object_vars($v) as $k => $x) {
                $p[] = $k . ': ' . self::value($x);
            }
            return '{' . implode(', ', $p) . '}';
        }
        return (string) $v;
    }

    private static function pairs(\stdClass $o): string
    {
        $p = [];
        foreach (get_object_vars($o) as $k => $v) {
            $p[] = $k . ' ' . $v;
        }
        return implode(', ', $p);
    }

    private static function cell(string $v): string
    {
        return str_replace(['|', "\n"], ['\\|', ' '], $v);
    }
}
