<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

use CodeSurface\Diff\DiffItem;

/**
 * Lookup of diff items by the identifier forms that upgrade notes use.
 */
final class ItemIndex
{
    /** @var array<string, list<DiffItem>> lower-cased FQCN => class-level and member items */
    private array $byClass = [];
    /** @var array<string, list<string>> lower-cased short class name => FQCNs (lower-cased) */
    private array $short = [];
    /** @var list<DiffItem> */
    private array $items;

    /** @param list<DiffItem> $items */
    public function __construct(array $items)
    {
        $this->items = $items;
        foreach ($items as $i) {
            $class = self::classOf($i->key);
            if ($class === null) {
                continue;
            }
            $lc = strtolower($class);
            $this->byClass[$lc][] = $i;
            $short = strtolower(substr($class, (int) strrpos('\\' . $class, '\\')));
            $this->short[$short][$lc] = true;
        }
        foreach ($this->short as $k => $v) {
            $this->short[$k] = array_keys($v);
        }
    }

    /** @return list<string> FQCNs (as in keys) with this short name */
    public function candidates(string $short): array
    {
        $out = [];
        foreach ($this->short[strtolower($short)] ?? [] as $lc) {
            $out[] = self::classOf($this->byClass[$lc][0]->key);
        }
        return $out;
    }

    /** @return list<DiffItem> class-level and member items of one FQCN */
    public function ofClass(string $fqcn): array
    {
        return $this->byClass[strtolower($fqcn)] ?? [];
    }

    /** @return list<DiffItem> */
    public function match(Span $span): array
    {
        return match ($span->form) {
            'fqcn' => $this->byClass[strtolower($span->value)] ?? [],
            'short-class' => count($this->short[strtolower($span->value)] ?? []) === 1 ? $this->byClass[$this->short[strtolower($span->value)][0]] : [],
            'member' => $this->members($span->value, (string) $span->member),
            'snake' => $this->filter(static fn (DiffItem $i): bool => in_array($i->key, [
                'dispatch:' . $span->value, 'handle:' . $span->value,
            ], true) || preg_match('~^handle:[a-z_]+/' . preg_quote($span->value, '~') . '$~', $i->key) === 1
                || preg_match('~^observer:[a-z_]+/' . preg_quote($span->value, '~') . '/~', $i->key) === 1),
            'template' => $this->filter(static fn (DiffItem $i): bool => str_starts_with($i->key, 'template:')
                && (str_contains($span->value, '::') ? str_ends_with($i->key, '/' . $span->value) : str_ends_with($i->key, '::' . $span->value))),
            'js-api' => $this->filter(static fn (DiffItem $i): bool => $i->key === 'api:' . $span->value),
            'js-event' => $this->filter(static fn (DiffItem $i): bool => in_array($i->key, ['dispatch:' . $span->value, 'listen:' . $span->value], true)),
            'config' => $this->filter(static fn (DiffItem $i): bool => in_array($i->key, ['field:' . $span->value, 'group:' . $span->value, 'section:' . $span->value, 'default:default/' . $span->value], true)
                || self::attr($i, 'config_path') === $span->value),
            default => [],
        };
    }

    /** @return list<DiffItem> */
    private function members(string $class, string $member): array
    {
        $fqcns = str_contains($class, '\\') ? [strtolower($class)] : ($this->short[strtolower($class)] ?? []);
        $out = [];
        foreach ($fqcns as $fq) {
            foreach ($this->byClass[$fq] ?? [] as $i) {
                if (self::memberOf($i->key) !== null && strcasecmp((string) self::memberOf($i->key), $member) === 0) {
                    $out[] = $i;
                }
            }
        }
        return $out;
    }

    /** @return list<DiffItem> */
    private function filter(callable $f): array
    {
        return array_values(array_filter($this->items, $f));
    }

    private static function attr(DiffItem $i, string $name): mixed
    {
        foreach ([$i->after, $i->before] as $side) {
            if ($side === null) {
                continue;
            }
            $a = $side['attributes'];
            $v = $a instanceof \CodeSurface\Snapshot\Obj ? ($a->values[$name] ?? null) : ($a instanceof \stdClass ? ($a->{$name} ?? null) : ($a[$name] ?? null));
            if ($v !== null) {
                return $v;
            }
        }
        return null;
    }

    /** FQCN of class-like and member keys of php-api and the kinds of rule packs that list class members. */
    public static function classOf(string $key): ?string
    {
        if (preg_match('~^(class|component|alias|method|property|const|case|listener|out):([^:@]+(?:\\\\[^:@]+)*)(::|@|$)~', $key, $m) !== 1) {
            return null;
        }
        return str_contains($m[2], '\\') || in_array($m[1], ['class', 'component', 'alias'], true) ? $m[2] : null;
    }

    private static function memberOf(string $key): ?string
    {
        return str_contains($key, '::') ? substr($key, strrpos($key, '::') + 2) : null;
    }
}
