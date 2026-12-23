<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `layout` rules. Letters per usage: reference, render. */
final class LayoutRules extends RuleTable
{
    public const RULES = [
        'layout.handle.added' => ['reference' => 'a', 'render' => 'a'],
        'layout.handle.removed' => ['reference' => 'b', 'render' => 'b'],
        'layout.handle.updates-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.handle.page-layout-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.added' => ['reference' => 'a', 'render' => 'a'],
        'layout.element.removed' => ['reference' => 'b', 'render' => 'b'],
        'layout.element.class-changed' => ['reference' => 'b', 'render' => 'b'],
        'layout.element.template-changed' => ['reference' => 'p', 'render' => 'b'],
        'layout.element.parent-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.order-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.arguments-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.arguments-component-changed' => ['reference' => 'b', 'render' => 'p'],
        'layout.element.flags-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.actions-changed' => ['reference' => 'p', 'render' => 'p'],
        'layout.element.label-changed' => ['reference' => 'a', 'render' => 'a'],
        'layout.element.html-changed' => ['reference' => 'a', 'render' => 'p'],
    ];

    public function usages(string $type): array
    {
        return self::u('reference', 'render');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        $g = str_starts_with($type, 'element:') ? 'element' : 'handle';
        return $this->simple($change, "layout.$g.added", "layout.$g.removed", $type, $deltas, static function (Delta $d) use ($g): string {
            if ($g === 'handle') {
                return $d->attribute() === 'updates' ? 'layout.handle.updates-changed' : 'layout.handle.page-layout-changed';
            }
            return match ($d->attribute()) {
                'class', 'component' => 'layout.element.class-changed',
                'template' => 'layout.element.template-changed',
                'parent' => 'layout.element.parent-changed',
                'before', 'after', 'as', 'destination' => 'layout.element.order-changed',
                'arguments' => preg_match('~^arguments\.(' . implode('|', [...array_map('preg_quote', Packs::merge(static fn (Pack $p): array => $p->componentArguments())), 'view_?model', 'viewModel']) . ')(\.|$)~', $d->path) === 1
                    ? 'layout.element.arguments-component-changed' : 'layout.element.arguments-changed',
                'remove', 'display', 'ifconfig', 'cacheable' => 'layout.element.flags-changed',
                'actions' => 'layout.element.actions-changed',
                'label_present' => 'layout.element.label-changed',
                default => 'layout.element.html-changed',
            };
        });
    }
}
