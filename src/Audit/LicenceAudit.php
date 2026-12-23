<?php

declare(strict_types=1);

namespace CodeSurface\Audit;

use CodeSurface\Snapshot\StringCap;

/**
 * Checks a surface.json against the licence boundary: no long strings (item keys
 * are names and exempt), no code
 * statements, no markup (config default values excepted), no paths outside the tree, no host paths.
 */
final class LicenceAudit
{
    private const STATEMENT = '~;\s*\n|\breturn\s|\{\s*\n|\bfunction\s*\(|=>\s*\{~';
    private const MARKUP = '~<(?:[a-zA-Z][\w-]*)(?:\s[^<>]*)?/?>~';
    private const HOST_PATH = '~(^|[\s"\'(])/(?:var|tmp|home|root|usr|etc)/~';

    /** @return list<string> violations, empty when the snapshot passes */
    public function audit(string $json): array
    {
        $doc = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $out = [];
        $this->strings($doc, '', static function (string $path, string $value) use (&$out): void {
            if (StringCap::exceeds($value) && preg_match('~^items\.\d+\.key$~', $path) !== 1) {
                $out[] = "$path: string longer than " . StringCap::LIMIT . ' characters';
            }
            if (preg_match(self::HOST_PATH, $value) === 1) {
                $out[] = "$path: host path";
            }
        });
        foreach ($doc['items'] ?? [] as $n => $item) {
            $where = "items[$n] {$item['kind']} {$item['key']}";
            // Markup can only leak through the kinds that read templates; elsewhere strings are allowed literal values
            // (printed constants and defaults, XML attribute values, config defaults).
            $markupChecked = in_array($item['kind'], ['templates', 'js-events'], true);
            $this->strings($item['attributes'], 'attributes', static function (string $path, string $value) use (&$out, $where, $markupChecked): void {
                if (preg_match(self::STATEMENT, $value) === 1) {
                    $out[] = "$where $path: looks like code";
                }
                if ($markupChecked && preg_match(self::MARKUP, $value) === 1) {
                    $out[] = "$where $path: looks like markup";
                }
            });
            foreach ($item['source'] as $s) {
                $p = $s['path'];
                if ($p === '' || $p[0] === '/' || str_contains($p, '..') || str_contains($p, '\\')) {
                    $out[] = "$where: source path '$p' is not tree-relative";
                }
            }
        }
        return $out;
    }

    /** @param callable(string, string): void $visit */
    private function strings(mixed $value, string $path, callable $visit): void
    {
        if (is_string($value)) {
            $visit($path, $value);
        } elseif (is_array($value)) {
            foreach ($value as $k => $v) {
                $this->strings($v, $path === '' ? (string) $k : "$path.$k", $visit);
            }
        }
    }
}
