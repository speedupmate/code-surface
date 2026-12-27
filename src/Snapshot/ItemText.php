<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

use CodeSurface\Check\SignatureFit;

/** An item's attributes as one line of text: a signature for a method, `name=value` for the rest. What says nothing is left out. */
final class ItemText
{
    /** Longest text, unless asked for more. */
    public const MAX = 300;

    /**
     * @param array<string, mixed> $a attributes as in the JSON of a snapshot
     * @param bool $full for an answer about a few items: up to 1000 characters, with deprecation notes and `nullable=false`
     */
    public static function of(string $kind, string $key, array $a, bool $full = false): string
    {
        $type = $kind === 'php-api' ? explode(':', $key, 2)[0] : '';
        $max = $full ? 1000 : self::MAX;
        $note = $full && ($a['deprecated'] ?? null) !== null ? ' deprecated=' . $a['deprecated'] : '';
        $flags = implode(' ', array_keys(array_filter(array_intersect_key($a, array_flip(['abstract', 'final', 'static', 'readonly', 'magic'])))));
        $list = static fn (string $word, string $name): string => ($a[$name] ?? []) === [] ? '' : " $word " . implode(', ', $a[$name]);
        if ($type === 'class') {
            return self::cut(trim("$flags {$a['type']}") . $list('extends', 'extends') . $list('implements', 'implements') . $list('uses', 'traits') . $note, 1000);
        }
        if ($type === 'method' || $type === 'function') {
            $params = array_map(static fn (array $p): string => trim((($p['type'] ?? null) === null ? '' : SignatureFit::show($p['type']) . ' ') . (($p['by_ref'] ?? false) ? '&' : '') . (($p['variadic'] ?? false) ? '...' : '') . '$' . $p['name']
                . (($p['default'] ?? null) === null ? '' : " = {$p['default']}")), $a['params'] ?? []);
            $returns = $a['return_type'] ?? $a['doc_return_type'] ?? null;
            return self::cut(trim(($a['visibility'] ?? '') . " $flags") . ' (' . implode(', ', $params) . ')' . ($returns === null ? '' : ': ' . SignatureFit::show($returns)) . $note, $max);
        }
        $out = [];
        foreach ($a as $name => $v) {
            // what a template contains is in its own lines (calls, events); its fingerprint says nothing here
            if ($v !== null && $v !== [] && ($v !== false || ($full && $name === 'nullable')) && !in_array($name, ['content_hash', 'calls', 'context_variables'], true)) {
                $out[] = "$name=" . self::value($v);
            }
        }
        return self::cut(implode(' ', $out), $max);
    }

    public static function value(mixed $v): string
    {
        return is_string($v) ? $v : (string) json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** One line of at most $max characters. */
    public static function cut(string $s, int $max = self::MAX): string
    {
        $s = trim((string) preg_replace('~\s+~u', ' ', $s));
        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
    }
}
