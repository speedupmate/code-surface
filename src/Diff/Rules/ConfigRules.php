<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `config` rules. Letters per usage: call, reference. */
final class ConfigRules extends RuleTable
{
    public const RULES = [
        'config.node.added' => [],
        'config.node.removed' => ['call' => 'b', 'reference' => 'b'],
        'config.field.path-changed' => ['call' => 'b', 'reference' => 'b'],
        'config.field.model-changed' => ['call' => 'p', 'reference' => 'p'],
        'config.node.scope-narrowed' => ['call' => 'p', 'reference' => 'p'],
        'config.node.scope-widened' => [],
        'config.node.depends-changed' => ['reference' => 'p'],
        'config.node.validate-changed' => [],
        'config.node.restore-changed' => [],
        'config.node.tab-or-resource-changed' => ['reference' => 'p'],
        'config.default.added' => [],
        'config.default.removed' => ['call' => 'p', 'reference' => 'p'],
        'config.default.value-changed' => ['call' => 'p', 'reference' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('call', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        $g = $type === 'default' ? 'default' : 'node';
        if ($change !== ChangeType::Changed) {
            return $this->result([["config.$g." . $change->value, null]], $type);
        }
        $applied = [];
        foreach ($deltas as $d) {
            foreach ($this->rules($g, $d) as $r) {
                $applied[] = [$r, $d];
            }
        }
        return $this->result($applied, $type);
    }

    /** @return list<string> */
    private function rules(string $g, Delta $d): array
    {
        if ($g === 'default') {
            return ['config.default.value-changed'];
        }
        return match ($d->attribute()) {
            'config_path' => ['config.field.path-changed'],
            'type', 'source_model', 'backend_model', 'frontend_model' => ['config.field.model-changed'],
            'show_in' => array_merge($d->before !== [] ? ['config.node.scope-narrowed'] : [], $d->after !== [] ? ['config.node.scope-widened'] : []),
            'depends' => ['config.node.depends-changed'],
            'validate' => ['config.node.validate-changed'],
            'can_restore' => ['config.node.restore-changed'],
            default => ['config.node.tab-or-resource-changed'],
        };
    }
}
