<?php

declare(strict_types=1);

namespace CodeSurface\Check;

/**
 * Whether one method can stand in for another by PHP's rules for overriding: it accepts every call the other accepts and
 * returns nothing the other does not. Signatures are arrays as in the php-api items: `params`, `return_type`, `static`,
 * `visibility`, `final`.
 */
final class SignatureFit
{
    /** @param \Closure(string $class, string $ancestor): ?bool $isA null when the classes are unknown */
    public function __construct(private readonly \Closure $isA)
    {
    }

    /**
     * @param array<string, mixed> $own the overriding method
     * @param array<string, mixed> $parent the overridden one
     * @return array{0: ?bool, 1: ?string, 2: ?string} true: fits, false: PHP refuses it, null: depends on classes that are not known; unless it fits,
     *         the reason and the part: `static`, `visibility`, `params` (their number and order), `types`, `return`
     */
    public function fits(array $own, array $parent): array
    {
        if (($parent['final'] ?? false) === true) {
            return [false, 'the method is final', 'final'];
        }
        if (($own['static'] ?? false) !== ($parent['static'] ?? false)) {
            return [false, ($parent['static'] ?? false) ? 'the method is static' : 'the method is not static', 'static'];
        }
        if (($parent['visibility'] ?? 'public') === 'public' && ($own['visibility'] ?? 'public') !== 'public') {
            return [false, 'the method is public', 'visibility'];
        }
        $unknown = null;
        $ownParams = array_values($own['params'] ?? []);
        $last = $ownParams === [] ? null : $ownParams[count($ownParams) - 1];
        $parentParams = array_values($parent['params'] ?? []);
        foreach ($parentParams as $n => $p) {
            $o = $ownParams[$n] ?? (($last['variadic'] ?? false) ? $last : null);
            if ($o === null) {
                return [false, "it has a parameter \${$p['name']}", 'params'];
            }
            if (($o['by_ref'] ?? false) !== ($p['by_ref'] ?? false) || (($p['variadic'] ?? false) && !($o['variadic'] ?? false))) {
                return [false, "parameter \${$p['name']} is passed differently", 'params'];
            }
            if (self::optional($p) && !self::optional($o)) {
                return [false, "parameter \${$p['name']} is optional", 'params'];
            }
            $ok = $this->accepts(self::paramType($o), self::paramType($p));
            if ($ok === false) {
                return [false, "parameter \${$p['name']} is " . self::show($p['type'] ?? null) . ', not ' . self::show($o['type'] ?? null), 'types'];
            }
            $unknown ??= $ok === null ? "parameter \${$p['name']} is " . self::show($p['type'] ?? null) : null;
        }
        foreach (array_slice($ownParams, count($parentParams)) as $o) {
            if (!self::optional($o)) {
                return [false, "it has no parameter \${$o['name']}", 'params'];
            }
        }
        if (self::parts($parent['return_type'] ?? null) !== null) {
            $ok = self::parts($own['return_type'] ?? null) === null ? false : $this->accepts(self::parts($parent['return_type']), self::parts($own['return_type']));
            if ($ok === false) {
                return [false, 'it returns ' . self::show($parent['return_type']) . ', not ' . self::show($own['return_type'] ?? null), 'return'];
            }
            $unknown ??= $ok === null ? 'it returns ' . self::show($parent['return_type']) : null;
        }
        return $unknown === null ? [true, null, null] : [null, $unknown, 'types'];
    }

    /** Whether a parameter takes every value of another one: true, false, or null when that depends on classes that are not known. */
    public function takes(array $own, array $given): ?bool
    {
        return $this->accepts(self::paramType($own), self::paramType($given));
    }

    private static function optional(array $p): bool
    {
        return ($p['variadic'] ?? false) || ($p['default'] ?? null) !== null;
    }

    /** `X $x = null` accepts null as `?X $x = null` does. @return list<string>|null */
    private static function paramType(array $p): ?array
    {
        $parts = self::parts($p['type'] ?? null);
        return $parts !== null && strtolower((string) ($p['default'] ?? '')) === 'null' && !in_array('null', $parts, true) ? [...$parts, 'null'] : $parts;
    }

    /**
     * Whether the wide type accepts every value of the narrow one; null for untyped.
     *
     * @param list<string>|null $wide
     * @param list<string>|null $narrow
     */
    private function accepts(?array $wide, ?array $narrow): ?bool
    {
        if ($wide === null || in_array('mixed', $wide, true)) {
            return $wide === null || $narrow !== ['void'] ? true : false;
        }
        if ($narrow === null || in_array('mixed', $narrow, true)) {
            return false;
        }
        $unknown = false;
        foreach ($narrow as $n) {
            if (in_array($n, $wide, true) || $n === 'never') {
                continue;
            }
            $result = false;
            foreach ($wide as $w) {
                $one = $this->part($w, $n);
                if ($one === true) {
                    $result = true;
                    break;
                }
                if ($one === null) {
                    $result = null;
                }
            }
            if ($result === false) {
                return false;
            }
            $unknown = $unknown || $result === null;
        }
        return $unknown ? null : true;
    }

    private function part(string $wide, string $narrow): ?bool
    {
        if (self::builtin($wide) || self::builtin($narrow)) {
            return match (true) {
                $wide === 'bool' => in_array($narrow, ['true', 'false'], true),
                $wide === 'iterable' => $narrow === 'array' || (self::builtin($narrow) ? false : $this->isA($narrow, 'traversable')),
                $wide === 'object' => !self::builtin($narrow) || in_array($narrow, ['self', 'static'], true),
                $wide === 'callable' => $narrow === 'closure' ? true : (self::builtin($narrow) ? false : null),
                in_array($wide, ['self', 'static'], true), in_array($narrow, ['self', 'static'], true) => self::builtin($wide) && self::builtin($narrow) && !in_array($wide, ['self', 'static'], true)
                    ? false : ($wide === 'self' && $narrow === 'static' ? true : null),
                default => false,
            };
        }
        return $this->isA($narrow, $wide);
    }

    private function isA(string $class, string $ancestor): ?bool
    {
        return ($this->isA)($class, $ancestor);
    }

    /** @return list<string>|null lower-case members of a type, `null` included; null when untyped */
    private static function parts(mixed $type): ?array
    {
        $type = trim(is_array($type) ? implode('|', array_filter($type, is_string(...))) : (string) $type);
        if ($type === '') {
            return null;
        }
        $out = [];
        if ($type[0] === '?') {
            $out[] = 'null';
            $type = substr($type, 1);
        }
        foreach (explode('|', str_replace(['(', ')'], '', $type)) as $t) {
            $out[] = strtolower(ltrim(trim($t), '\\'));
        }
        return array_values(array_unique($out));
    }

    private static function builtin(string $t): bool
    {
        return in_array($t, ['null', 'int', 'float', 'string', 'bool', 'false', 'true', 'array', 'iterable', 'callable', 'object', 'void', 'never', 'self', 'static', 'mixed'], true);
    }

    public static function show(mixed $type): string
    {
        $type = is_array($type) ? implode('|', array_filter($type, is_string(...))) : (string) $type;
        return $type === '' ? 'untyped' : $type;
    }
}
