<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/** `js-events` rules. Letters per usage: call, listen, render. */
final class JsEventsRules extends RuleTable
{
    public const RULES = [
        'js-events.dispatch.added' => [],
        'js-events.dispatch.removed' => ['listen' => 'b'],
        'js-events.dispatch.targets-removed' => ['listen' => 'b'],
        'js-events.dispatch.targets-added' => [],
        'js-events.listen.added' => [],
        'js-events.listen.removed' => ['call' => 'p'],
        'js-events.listen.targets-changed' => ['call' => 'p'],
        'js-events.event.mechanisms-changed' => [],
        'js-events.api.added' => [],
        'js-events.api.removed' => ['call' => 'b', 'render' => 'b'],
        'js-events.api.defined-added' => [],
        'js-events.api.used-only-changed' => [],
        'js-events.api.deprecated' => ['call' => 'p', 'render' => 'p'],
        'js-events.api.doc-changed' => [],
    ];

    public function usages(string $type): array
    {
        return self::u('call', 'listen', 'render');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        if ($change === ChangeType::Added) {
            return $this->result([["js-events.$type.added", null]], $type);
        }
        if ($change === ChangeType::Removed) {
            $rule = $type === 'api' && !in_array('defined', $before['roles'] ?? [], true) ? 'js-events.api.used-only-changed' : "js-events.$type.removed";
            return $this->result([[$rule, null]], $type);
        }
        $applied = [];
        foreach ($deltas as $d) {
            $applied[] = [$this->rule($type, $d), $d];
        }
        return $this->result($applied, $type);
    }

    private function rule(string $type, Delta $d): string
    {
        if ($type === 'api') {
            if ($d->attribute() === 'deprecated') {
                return $d->before === null ? 'js-events.api.deprecated' : 'js-events.api.doc-changed';
            }
            if (in_array('defined', $d->before, true)) {
                return 'js-events.api.removed';
            }
            return in_array('defined', $d->after, true) ? 'js-events.api.defined-added' : 'js-events.api.used-only-changed';
        }
        if ($d->attribute() === 'mechanisms') {
            return 'js-events.event.mechanisms-changed';
        }
        if ($type === 'listen') {
            return 'js-events.listen.targets-changed';
        }
        return $d->before !== [] ? 'js-events.dispatch.targets-removed' : 'js-events.dispatch.targets-added';
    }
}
