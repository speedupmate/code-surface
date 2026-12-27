<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as U;

/**
 * Caller-aware member changes. The diff rates a member change for the worst usage. For a usage that only
 * calls the member, some changes cannot break it:
 *
 * - a parameter type that only widens (wider union, nullable added, a parent type, mixed or untyped);
 * - a parameter that gains a default, or a new optional parameter;
 * - a return type that only narrows (untyped or mixed to a type, a union losing members, a subtype).
 *
 * Those stay breaking for usages that override or implement the member (extends/implements, plugins, preferences:
 * usage kind `override`). The rating is per finding; diffs keep their per-usage impacts.
 */
final class CallerAwareRating
{
    private const RANK = ['additive' => 0, 'possibly-breaking' => 1, 'breaking' => 2];

    /** @param callable(string $class, string $ancestor): ?bool $isA true/false when known, null when the classes are unknown */
    public function __construct(private $isA)
    {
    }

    /**
     * @param array<string, mixed> $item diff item (kind, key, change, impacts, severity, changes)
     * @param int|null $args how many arguments the call passes; null when not known
     * @return array{0: string, 1: ?string} severity for this usage, and the reason when it is lower than the diff's
     */
    public function rate(array $item, U $usage, ?int $args = null): array
    {
        $base = $item['impacts'][$usage->value] ?? $item['severity'];
        // A documented magic member (`@method`, php-api 2) is behaviour of __call or a convention (Magewire 1
        // documents its lifecycle hooks this way), not a declared method: changing or dropping the tag is at most
        // possibly-breaking, for calls and overrides alike.
        if (($item['before']['attributes']['magic'] ?? false) === true || ($item['after']['attributes']['magic'] ?? false) === true) {
            if (preg_match('~^method:(.+)::(\w+)$~', (string) $item['key'], $m) === 1 && $base !== 'additive'
                && in_array(strtolower($m[2]), self::hooks()[strtolower($m[1])] ?? [], true)) {
                return ['additive', "lifecycle hook {$m[2]}() is called by name when a component defines it; only its @method documentation changed (diff rates it $base)"];
            }
            if ($base === 'breaking') {
                $what = $item['change'] === 'removed' ? 'no longer documented' : ($item['change'] === 'added' ? 'newly documented' : 'documentation changed');
                return ['possibly-breaking', "documented magic member (@method), $what: behaviour comes from __call or a convention, not a declared method (diff rates it $base)"];
            }
            return [$base, null];
        }
        if ($usage !== U::Call || $item['change'] !== 'changed' || ($item['changes'] ?? []) === []) {
            return [$base, null];
        }
        $worst = 'additive';
        $relaxed = [];
        foreach ($item['changes'] as $c) {
            $impact = $this->ruleImpact($c['rule'], $item, $usage);
            $why = $this->harmlessForCallers($c);
            if ($why !== null && $impact !== 'additive') {
                $relaxed[] = "{$c['path']} $why";
                $impact = 'additive';
            }
            if ($c['rule'] === 'php-api.method.param-removed' && ($left = self::lastRemoved($item['before']['attributes']['params'] ?? [], $item['after']['attributes']['params'] ?? null)) !== null) {
                [$impact, $relaxed[]] = $args !== null && $args <= $left ? ['additive', "{$c['path']} is a parameter the call does not pass"]
                    : ['possibly-breaking', "{$c['path']} is gone: PHP ignores the extra argument, the method no longer uses it"];
            }
            if (self::RANK[$impact] > self::RANK[$worst]) {
                $worst = $impact;
            }
        }
        if ($relaxed === [] || self::RANK[$worst] >= self::RANK[$base]) {
            return [$base, null];
        }
        return [$worst, 'call only: ' . implode('; ', $relaxed) . " (stays $base for overrides and implementations)"];
    }

    /**
     * How many parameters are left when a method lost its last ones; null when others changed places.
     *
     * @param array<array<string, mixed>> $before
     * @param array<array<string, mixed>>|null $after
     */
    public static function lastRemoved(array $before, ?array $after): ?int
    {
        return $after !== null && count($after) < count($before) && array_slice(array_column($before, 'name'), 0, count($after)) === array_column($after, 'name') ? count($after) : null;
    }

    /** @return array<string, list<string>> */
    private static function hooks(): array
    {
        static $hooks = null;
        return $hooks ??= \CodeSurface\Package\PackageConfig::load()->lifecycleHooks();
    }

    /** @var array<string, array<string, string>>|null */
    private ?array $letters = null;

    /** @return array<string, array<string, string>> rule => usage => letter, of the PHP rules and those of the rule packs */
    private function letters(): array
    {
        if ($this->letters === null) {
            $this->letters = \CodeSurface\Diff\Rules\PhpApiRules::RULES;
            foreach (\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->rules()) as $rules) {
                if ($rules instanceof \CodeSurface\Diff\Rules\RuleTable) {
                    $this->letters += $rules::RULES;
                }
            }
        }
        return $this->letters;
    }

    /** Impact of one change rule for the usage: the item's impact when it has a single rule, else looked up. */
    public function ruleImpact(string $rule, array $item, U $usage): string
    {
        $letter = $this->letters()[$rule][$usage->value] ?? null;
        return match ($letter) {
            'a' => 'additive',
            'p' => 'possibly-breaking',
            'b' => 'breaking',
            default => $item['impacts'][$usage->value] ?? $item['severity'],
        };
    }

    private function harmlessForCallers(array $c): ?string
    {
        $path = (string) $c['path'];
        return match (true) {
            $c['rule'] === 'php-api.method.param-added-optional' => 'is a new optional parameter',
            $c['rule'] === 'php-api.method.param-default-added' => 'gained a default',
            (bool) preg_match('~^params\[\d+\]\.type$~', $path) && $this->widens($c['before'], $c['after']) => 'widened ' . self::show($c['before']) . ' → ' . self::show($c['after']),
            $path === 'return_type' && $this->widens($c['after'], $c['before']) => 'narrowed ' . self::show($c['before']) . ' → ' . self::show($c['after']),
            default => null,
        };
    }

    /** Whether every value of type $narrow is accepted by type $wide (null type = untyped = mixed). */
    public function widens(mixed $narrow, mixed $wide): bool
    {
        $w = self::parts($wide);
        if ($w === null || in_array('mixed', $w, true)) {
            return true;
        }
        $n = self::parts($narrow);
        if ($n === null || in_array('mixed', $n, true)) {
            return false;
        }
        foreach ($n as $t) {
            if (in_array($t, $w, true)) {
                continue;
            }
            $ok = false;
            foreach ($w as $candidate) {
                if (($candidate === 'object' && !self::isScalar($t)) || ($candidate === 'iterable' && $t === 'array')
                    || (!self::isScalar($t) && !self::isScalar($candidate) && ($this->isA)($t, $candidate) === true)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string>|null lower-case type names, `null` included for nullable; null when untyped */
    private static function parts(mixed $type): ?array
    {
        if (is_array($type)) {
            $type = implode('|', array_filter($type, 'is_string')); // a long native type as its members
        }
        if (!is_string($type) || trim($type) === '') {
            return null;
        }
        $type = trim($type);
        $out = [];
        if (str_starts_with($type, '?')) {
            $out[] = 'null';
            $type = substr($type, 1);
        }
        foreach (preg_split('~\|~', str_replace(['(', ')'], '', $type)) ?: [] as $t) {
            if (str_contains($t, '&')) {
                return [strtolower(ltrim($t, '\\'))]; // intersections: compare as a whole
            }
            $out[] = strtolower(ltrim(trim($t), '\\'));
        }
        return array_values(array_unique($out));
    }

    private static function isScalar(string $t): bool
    {
        return in_array($t, ['null', 'int', 'float', 'string', 'bool', 'false', 'true', 'array', 'iterable', 'callable', 'object', 'void', 'never', 'self', 'static', 'mixed'], true);
    }

    private static function show(mixed $type): string
    {
        if (is_array($type)) {
            $type = implode('|', array_filter($type, 'is_string'));
        }
        return is_string($type) && $type !== '' ? $type : '(untyped)';
    }
}
