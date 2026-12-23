<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;
use CodeSurface\Diff\Rules\RuleTable;

/** `magewire` rules. Letters per usage: call, override, listen, render. */
final class MagewireRules extends RuleTable
{
    public const RULES = [
        'magewire.component.added' => [],
        'magewire.component.removed' => ['call' => 'b', 'override' => 'b', 'listen' => 'b', 'render' => 'b'],
        'magewire.component.major-changed' => ['call' => 'b', 'override' => 'b', 'listen' => 'b', 'render' => 'b'],
        'magewire.component.bc-opt-out' => ['call' => 'b', 'override' => 'b', 'listen' => 'p', 'render' => 'b'],
        'magewire.component.attributes-changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.component.uncallables-added' => ['call' => 'b', 'override' => 'a', 'listen' => 'a', 'render' => 'b'],
        'magewire.component.uncallables-removed' => [],
        'magewire.component.loader-changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.component.hooks-changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.component.parent-changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.component.binding-removed' => ['call' => 'b', 'override' => 'a', 'listen' => 'a', 'render' => 'b'],
        'magewire.component.binding-added' => [],
        'magewire.property.added' => [],
        'magewire.property.removed' => ['call' => 'b', 'override' => 'b', 'listen' => 'a', 'render' => 'b'],
        'magewire.property.type-changed' => ['call' => 'b', 'override' => 'b', 'listen' => 'a', 'render' => 'b'],
        'magewire.property.locked' => ['call' => 'a', 'override' => 'a', 'listen' => 'a', 'render' => 'b'],
        'magewire.property.default-changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.property.changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.method.added' => [],
        'magewire.method.removed' => ['call' => 'b', 'override' => 'b', 'listen' => 'a', 'render' => 'b'],
        'magewire.method.params-changed' => ['call' => 'b', 'override' => 'b', 'listen' => 'a', 'render' => 'b'],
        'magewire.method.changed' => ['call' => 'p', 'override' => 'p', 'listen' => 'a', 'render' => 'p'],
        'magewire.listener.added' => [],
        'magewire.listener.removed' => ['call' => 'a', 'override' => 'p', 'listen' => 'b', 'render' => 'a'],
        'magewire.listener.handler-changed' => ['call' => 'a', 'override' => 'b', 'listen' => 'a', 'render' => 'a'],
        'magewire.out.added' => [],
        'magewire.out.removed' => ['call' => 'a', 'override' => 'a', 'listen' => 'b', 'render' => 'a'],
    ];

    public function usages(string $type): array
    {
        return self::u('call', 'listen', 'override', 'render');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        if ($change !== ChangeType::Changed) {
            return $this->result([["magewire.$type." . $change->value, null]], $type);
        }
        $applied = [];
        foreach ($deltas as $d) {
            foreach ($this->rules($type, $d) as $r) {
                $applied[] = [$r, $d];
            }
        }
        return $this->result($applied, $type);
    }

    /** @return list<string> */
    private function rules(string $type, Delta $d): array
    {
        $attr = $d->attribute();
        $set = $d->type === 'set';
        $added = $set ? $d->after : [];
        $removed = $set ? $d->before : [];
        return match ($type) {
            'component' => match ($attr) {
                'magewire_major' => ['magewire.component.major-changed'],
                'php_attributes' => [array_filter($added, static fn ($a) => str_contains((string) $a, 'HandleBackwardsCompatibility(enabled: false)')) !== []
                    ? 'magewire.component.bc-opt-out' : 'magewire.component.attributes-changed'],
                'uncallables' => array_merge($added !== [] ? ['magewire.component.uncallables-added'] : [], $removed !== [] ? ['magewire.component.uncallables-removed'] : []),
                'loader' => ['magewire.component.loader-changed'],
                'lifecycle_hooks' => ['magewire.component.hooks-changed'],
                'layout_bindings' => array_merge($removed !== [] ? ['magewire.component.binding-removed'] : [], $added !== [] ? ['magewire.component.binding-added'] : []),
                default => ['magewire.component.parent-changed'],
            },
            'property' => match ($attr) {
                'type' => ['magewire.property.type-changed'],
                'default' => ['magewire.property.default-changed'],
                'php_attributes' => [array_filter($added, static fn ($a) => preg_match('~(^|\\\\)Locked(\(|$)~', (string) $a) === 1) !== []
                    ? 'magewire.property.locked' : 'magewire.property.changed'],
                default => ['magewire.property.changed'],
            },
            'method' => $attr === 'params' ? ['magewire.method.params-changed'] : ['magewire.method.changed'],
            'listener' => ['magewire.listener.handler-changed'],
            default => ['magewire.method.changed'],
        };
    }
}
