<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Canonical encoding of surface.json and diff.json.
 *
 * - Object keys sorted by byte order, recursively.
 * - Lists sorted by the byte order of their elements' canonical encoding, except lists under an
 *   ordered name (params, steps, items, source; in diffs also changes, docs, evidence, heading,
 *   documented_only, requires), which keep the order they were given (callers sort them).
 * - Obj and non-list arrays are objects; an empty Obj encodes as {}, an empty array as [].
 */
final class CanonicalJson
{
    /** Lists that keep their given order: attribute lists (params, steps) and the envelope lists
     * items (sorted by kind, key by the writer) and source (sorted by path, line by Item). */
    public const ORDERED = ['params', 'steps', 'items', 'source', 'changes', 'docs', 'evidence', 'heading', 'documented_only', 'requires', 'findings', 'notes', 'extension_findings', 'deprecated_uses', 'places'];

    private const FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public static function encode(mixed $value): string
    {
        return json_encode(self::normalize($value), self::FLAGS | JSON_PRETTY_PRINT) . "\n";
    }

    public static function encodeCompact(mixed $value): string
    {
        return json_encode(self::normalize($value), self::FLAGS);
    }

    public static function normalize(mixed $value, ?string $name = null): mixed
    {
        if ($value instanceof Obj) {
            return self::object($value->values);
        }
        if ($value instanceof \stdClass) {
            return self::object(get_object_vars($value));
        }
        if (is_array($value)) {
            if ($value !== [] && !array_is_list($value)) {
                return self::object($value);
            }
            $list = array_map(static fn (mixed $v): mixed => self::normalize($v), $value);
            if ($name === null || !in_array($name, self::ORDERED, true)) {
                $keyed = [];
                foreach ($list as $v) {
                    $keyed[] = [json_encode($v, self::FLAGS), $v];
                }
                usort($keyed, static fn (array $a, array $b): int => strcmp($a[0], $b[0]));
                $list = array_column($keyed, 1);
            }
            return $list;
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        throw new \InvalidArgumentException('Cannot encode value of type ' . get_debug_type($value));
    }

    /** @param array<array-key, mixed> $values */
    private static function object(array $values): \stdClass
    {
        $keys = array_map('strval', array_keys($values));
        $pairs = array_combine($keys, array_values($values));
        ksort($pairs, SORT_STRING);
        $out = new \stdClass();
        foreach ($pairs as $k => $v) {
            $out->{(string) $k} = self::normalize($v, (string) $k);
        }
        return $out;
    }
}
