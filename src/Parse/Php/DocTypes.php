<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Docblock types resolved like code (php-api `@method`/`@return`, PhpUsages `@var`): names through the
 * file's namespace and `use` imports; unions, nullable, `X[]` and generics (`array<string, X>`, `list<X>`,
 * `iterable<X>`, `\Traversable<X>`) kept with their element types.
 */
final class DocTypes
{
    private const SCALARS = ['int', 'float', 'string', 'bool', 'boolean', 'integer', 'double', 'array', 'mixed', 'void', 'null', 'callable', 'iterable',
        'object', 'false', 'true', 'self', 'static', 'resource', 'never', 'list', 'non-empty-array', 'non-empty-list', 'array-key', 'class-string', 'positive-int', 'non-empty-string'];

    /** Longest resolved type kept (the snapshot attribute cap). */
    public const MAX = 200;

    /**
     * A docblock type resolved for a snapshot attribute. Within MAX characters: the type as a string. Longer: a list of
     * short parts that loses no class: every class of the union (nullable stripped, generic classes by their name)
     * and `array<X>` for every element type, so the licence cap on long strings never drops a class.
     *
     * @param array<string, string> $uses lower-case alias => FQCN
     * @return string|list<string>|null
     */
    public static function resolveCapped(string $type, string $namespace, array $uses): string|array|null
    {
        $r = self::resolve($type, $namespace, $uses);
        if (strlen($r) <= self::MAX) {
            return $r;
        }
        $parts = self::classes($r);
        foreach (self::elements($r) as $e) {
            $parts[] = "array<$e>";
        }
        $parts = array_values(array_unique(array_filter($parts, static fn (string $p): bool => strlen($p) <= self::MAX)));
        sort($parts, SORT_STRING);
        return $parts === [] ? null : $parts;
    }

    /** @param array<string, string> $uses lower-case alias => FQCN */
    public static function resolve(string $type, string $namespace, array $uses): string
    {
        $parts = [];
        foreach (self::splitTop($type, '|') as $t) {
            $t = trim($t);
            $nullable = str_starts_with($t, '?');
            $t = ltrim($t, '?');
            $suffix = '';
            while (str_ends_with($t, '[]')) {
                $t = substr($t, 0, -2);
                $suffix .= '[]';
            }
            if (preg_match('~^(array|list|object|non-empty-array|non-empty-list)\s*\{~i', $t, $shape) === 1) {
                $parts[] = ($nullable ? '?' : '') . strtolower($shape[1]) . $suffix; // array shapes: keys are not types
                continue;
            }
            if (preg_match('~^(callable|\\?Closure)\s*\(~i', $t, $call) === 1) {
                $parts[] = ($nullable ? '?' : '') . ltrim($call[1], '\\'); // callable signatures
                continue;
            }
            $generic = '';
            if (preg_match('~^([^<]+)<(.*)>$~s', $t, $g) === 1) {
                $t = $g[1];
                $generic = '<' . implode(', ', array_map(static fn (string $p): string => self::resolve(trim($p), $namespace, $uses), self::splitTop($g[2], ','))) . '>';
            }
            $parts[] = ($nullable ? '?' : '') . self::name($t, $namespace, $uses) . $generic . $suffix;
        }
        return implode('|', $parts);
    }

    /** @param array<string, string> $uses */
    public static function name(string $t, string $namespace, array $uses): string
    {
        $lower = strtolower($t);
        if ($lower === '$this') {
            return 'static';
        }
        if (in_array($lower, self::SCALARS, true) || $t === '') {
            return $t;
        }
        if (str_starts_with($t, '\\')) {
            return substr($t, 1);
        }
        $first = strtolower(explode('\\', $t)[0]);
        return isset($uses[$first]) ? $uses[$first] . substr($t, strlen($first)) : ($namespace === '' ? $t : $namespace . '\\' . $t);
    }

    /** @param list<\PhpParser\Node> $stmts @return array<string, string> lower-case alias => FQCN of `use` imports */
    public static function uses(array $stmts): array
    {
        $out = [];
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($stmts, Stmt\Use_::class) as $use) {
            if ($use->type === Stmt\Use_::TYPE_NORMAL) {
                foreach ($use->uses as $u) {
                    $out[strtolower($u->getAlias()->toString())] = $u->name->toString();
                }
            }
        }
        foreach ($finder->findInstanceOf($stmts, Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $u) {
                $out[strtolower($u->getAlias()->toString())] = $group->prefix->toString() . '\\' . $u->name->toString();
            }
        }
        return $out;
    }

    /** The `@return` type of a docblock, unresolved, or null. */
    public static function returnTag(?string $doc): ?string
    {
        if ($doc === null || preg_match('~@return\s+~', $doc, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        $t = self::readType($doc, $m[0][1] + strlen($m[0][0]));
        return $t === '' ? null : $t;
    }

    /** @return array<string, string> variable => type of `@var Type $name` tags (unresolved) */
    public static function varTags(?string $doc): array
    {
        $out = [];
        if ($doc === null || \CodeSurface\Support\Regex::matchAll('~@var\s+~', $doc, $all, PREG_OFFSET_CAPTURE) === 0) {
            return $out;
        }
        foreach ($all[0] as [$tag, $at]) {
            $start = $at + strlen($tag);
            $type = self::readType($doc, $start);
            if ($type !== '' && preg_match('~^\s+\$(\w+)~', substr($doc, $start + strlen($type)), $v) === 1) {
                $out[$v[1]] = $type;
            }
        }
        return $out;
    }

    /** A type starting at $pos: up to the first whitespace outside `<…>`. */
    private static function readType(string $s, int $pos): string
    {
        $depth = 0;
        $out = '';
        for ($i = $pos, $n = strlen($s); $i < $n; $i++) {
            $ch = $s[$i];
            if ($ch === '<' || $ch === '{' || $ch === '(') {
                $depth++;
            } elseif ($ch === '>' || $ch === '}' || $ch === ')') {
                $depth--;
            } elseif (ctype_space($ch) && $depth <= 0) {
                break;
            }
            $out .= $ch;
        }
        return rtrim($out, '*/');
    }

    /** Class names a resolved type allows (no scalars, no arrays). @return list<string> */
    public static function classes(string $resolved): array
    {
        $out = [];
        foreach (self::splitTop($resolved, '|') as $t) {
            $t = ltrim(trim($t), '?');
            if (str_contains($t, '<') && !str_ends_with($t, '[]')) {
                $t = trim(substr($t, 0, (int) strpos($t, '<'))); // Collection<E> is a Collection; array<…>, list<…> are not classes
            }
            $lower = strtolower($t);
            // self/static stay: callers map them to the declaring class
            if ($t === '' || str_ends_with($t, '[]') || (in_array($lower, self::SCALARS, true) && !in_array($lower, ['self', 'static'], true))) {
                continue;
            }
            $out[] = $t;
        }
        return $out;
    }

    /** Element class names of an iterable type: `X[]`, `array<K, X>`, `list<X>`, `iterable<X>`, `Traversable<X>`. @return list<string> */
    public static function elements(string $resolved): array
    {
        $out = [];
        foreach (self::splitTop($resolved, '|') as $t) {
            $t = ltrim(trim($t), '?');
            if (str_ends_with($t, '[]')) {
                array_push($out, ...self::classes(substr($t, 0, -2)));
            } elseif (preg_match('~^[^<]+<(.*)>$~s', $t, $g) === 1) {
                $params = self::splitTop($g[1], ',');
                array_push($out, ...self::classes(trim((string) end($params))));
            }
        }
        return array_values(array_unique($out));
    }

    /** Splits on a separator outside `<…>`. @return list<string> */
    public static function splitTop(string $s, string $sep): array
    {
        $out = [];
        $depth = 0;
        $cur = '';
        foreach (str_split($s) as $ch) {
            if ($ch === '<' || $ch === '{' || $ch === '(') {
                $depth++;
            } elseif ($ch === '>' || $ch === '}' || $ch === ')') {
                $depth--;
            }
            if ($ch === $sep && $depth === 0) {
                $out[] = $cur;
                $cur = '';
                continue;
            }
            $cur .= $ch;
        }
        $out[] = $cur;
        return array_values(array_filter(array_map('trim', $out), static fn (string $p): bool => $p !== ''));
    }
}
