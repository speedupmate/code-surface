<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Checks snapshot items against the data format.
 */
final class ItemValidator
{
    /** @param array<string, true>|null $treePaths when given, every source path must be one of them */
    public function validate(Item $item, ?array $treePaths = null): void
    {
        $type = KeyGrammar::typeOf($item->kind, $item->key);
        if ($type === null) {
            throw InvalidItem::for($item, 'key does not match the grammar of its kind');
        }
        $names = array_map('strval', array_keys($item->attributes));
        sort($names, SORT_STRING);
        $expected = KeyGrammar::attributesOf($item->kind, $type);
        if ($names !== $expected) {
            throw InvalidItem::for($item, sprintf(
                'attributes of type %s must be [%s], got [%s]',
                $type,
                implode(', ', $expected),
                implode(', ', $names),
            ));
        }
        foreach ($item->attributes as $name => $value) {
            $this->checkValue($item, (string) $name, $value);
        }
        if ($item->sources === []) {
            throw InvalidItem::for($item, 'source must not be empty');
        }
        foreach ($item->sources as $s) {
            $this->checkLocation($item, $s, $treePaths);
        }
        if ($item->extractor->version < 1 || $item->extractor->id === '') {
            throw InvalidItem::for($item, 'extractor id must be set and version must be >= 1');
        }
    }

    /** @param iterable<Item> $items */
    public function assertUnique(iterable $items): void
    {
        $seen = [];
        foreach ($items as $item) {
            if (isset($seen[$item->id()])) {
                throw InvalidItem::for($item, 'duplicate (kind, key)');
            }
            $seen[$item->id()] = true;
        }
    }

    private function checkValue(Item $item, string $path, mixed $value): void
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw InvalidItem::for($item, "attribute $path is not a finite number");
            }
            return;
        }
        if (is_string($value)) {
            if (StringCap::exceeds($value)) {
                throw InvalidItem::for($item, "attribute $path is longer than " . StringCap::LIMIT . ' characters');
            }
            if (!mb_check_encoding($value, 'UTF-8')) {
                throw InvalidItem::for($item, "attribute $path is not valid UTF-8");
            }
            return;
        }
        $children = $value instanceof Obj ? $value->values : (is_array($value) ? $value : null);
        if ($children === null) {
            throw InvalidItem::for($item, "attribute $path has unsupported type " . get_debug_type($value));
        }
        foreach ($children as $k => $child) {
            $this->checkValue($item, $path . '.' . $k, $child);
        }
    }

    /** @param array<string, true>|null $treePaths */
    private function checkLocation(Item $item, SourceLocation $s, ?array $treePaths): void
    {
        $p = $s->path;
        if ($p === '' || $p[0] === '/' || str_starts_with($p, './') || str_contains($p, '\\')
            || in_array('..', explode('/', $p), true) || preg_match('~^[A-Za-z]:~', $p) === 1) {
            throw InvalidItem::for($item, "source path '$p' must be relative to the package root");
        }
        if ($treePaths !== null && !isset($treePaths[$p])) {
            throw InvalidItem::for($item, "source path '$p' is not a file of the tree");
        }
        if ($s->line < 1 || ($s->endLine !== null && $s->endLine < $s->line)) {
            throw InvalidItem::for($item, "source line of '$p' must be >= 1 and end_line >= line");
        }
    }
}
