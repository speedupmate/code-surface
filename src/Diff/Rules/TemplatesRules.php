<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `templates` rules. Letters per usage: reference, render. */
final class TemplatesRules extends RuleTable
{
    public const RULES = [
        'templates.template.added' => ['reference' => 'a', 'render' => 'a'],
        'templates.template.removed' => ['reference' => 'b', 'render' => 'b'],
        'templates.template.content-changed' => ['reference' => 'a', 'render' => 'p'],
        'templates.template.context-added' => ['reference' => 'a', 'render' => 'p'],
        'templates.template.context-removed' => ['reference' => 'a', 'render' => 'a'],
        'templates.template.children-added' => ['reference' => 'a', 'render' => 'a'],
        'templates.template.children-removed' => ['reference' => 'p', 'render' => 'b'],
        'templates.template.wire-added' => ['reference' => 'a', 'render' => 'a'],
        'templates.template.wire-removed' => ['reference' => 'a', 'render' => 'b'],
    ];

    public function usages(string $type): array
    {
        return self::u('reference', 'render');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        if ($change !== ChangeType::Changed) {
            return $this->result([[$change === ChangeType::Added ? 'templates.template.added' : 'templates.template.removed', null]], $type);
        }
        $applied = [];
        foreach ($deltas as $d) {
            $attr = $d->attribute();
            if ($attr === 'content_hash') {
                $applied[] = ['templates.template.content-changed', $d];
                continue;
            }
            $group = match ($attr) {
                'child_html' => 'children',
                'wire' => 'wire',
                default => 'context',
            };
            // set deltas: before = removed members, after = added members
            if ($d->before !== []) {
                $applied[] = ["templates.template.$group-removed", $d];
            }
            if ($d->after !== []) {
                $applied[] = ["templates.template.$group-added", $d];
            }
        }
        return $this->result($applied, $type);
    }
}
