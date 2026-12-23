<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Classification;
use CodeSurface\Diff\Delta;
use CodeSurface\Diff\DiffContext;

/**
 * `php-api` rules. Letters per usage: call, override, reference.
 */
final class PhpApiRules extends RuleTable
{
    public const RULES = [
        'php-api.class.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.class.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.class.replaced-by-alias' => ['call' => 'a', 'override' => 'p', 'reference' => 'a'],
        'php-api.class.type-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.class.enum-backing-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.class.became-abstract' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.class.became-final' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.class.became-readonly' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.class.flag-relaxed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.class.parent-changed' => ['call' => 'p', 'override' => 'b', 'reference' => 'a'],
        'php-api.class.interface-removed' => ['call' => 'b', 'override' => 'p', 'reference' => 'a'],
        'php-api.class.interface-added' => ['call' => 'a', 'override' => 'p', 'reference' => 'a'],
        'php-api.class.traits-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.class.attributes-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.class.deprecated' => ['call' => 'p', 'override' => 'p', 'reference' => 'p'],
        'php-api.class.api-changed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.interface.method-added' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.method.abstract-added' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.method.magic-removed' => ['call' => 'p', 'override' => 'p', 'reference' => 'p'],
        'php-api.method.magic-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.method.constructor-compatible' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.method.visibility-narrowed' => ['call' => 'b', 'override' => 'p', 'reference' => 'b'],
        'php-api.method.visibility-widened' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.static-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.method.became-final' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.became-abstract' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.flag-relaxed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.method.return-type-changed' => ['call' => 'p', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-added-required' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-added-optional' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-renamed' => ['call' => 'p', 'override' => 'a', 'reference' => 'a'],
        'php-api.method.param-type-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-default-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.method.param-default-removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-default-added' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-byref-or-variadic-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.param-promotion-changed' => ['call' => 'p', 'override' => 'b', 'reference' => 'a'],
        'php-api.method.attributes-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.method.deprecated' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.member.doc-changed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.member.moved-to-ancestor' => ['call' => 'a', 'override' => 'p', 'reference' => 'a'],
        'php-api.const.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.const.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.const.value-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.const.visibility-narrowed' => ['call' => 'b', 'override' => 'p', 'reference' => 'a'],
        'php-api.const.type-changed' => ['call' => 'p', 'override' => 'b', 'reference' => 'a'],
        'php-api.const.became-final' => ['call' => 'a', 'override' => 'b', 'reference' => 'a'],
        'php-api.const.flag-relaxed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.case.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.case.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.case.value-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.property.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.property.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.property.type-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.property.visibility-narrowed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.property.became-readonly' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.property.static-changed' => ['call' => 'b', 'override' => 'b', 'reference' => 'a'],
        'php-api.property.default-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.property.hooks-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'a'],
        'php-api.property.flag-relaxed' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.alias.added' => ['call' => 'a', 'override' => 'a', 'reference' => 'a'],
        'php-api.alias.removed' => ['call' => 'b', 'override' => 'b', 'reference' => 'b'],
        'php-api.alias.target-changed' => ['call' => 'p', 'override' => 'p', 'reference' => 'p'],
    ];

    /** Parameters are compared by position, so an added one is the last: a subclass that calls the parent as before still can. */
    private const CONSTRUCTOR_COMPATIBLE = ['php-api.method.param-added-optional', 'php-api.method.param-default-added', 'php-api.method.param-promotion-changed'];

    public function usages(string $type): array
    {
        return $type === 'function' ? self::u('call') : self::u('call', 'override', 'reference');
    }

    public function classify(string $type, ChangeType $change, ?array $before, ?array $after, array $deltas, DiffContext $ctx, string $key): Classification
    {
        $t = $type === 'function' ? 'method' : $type;
        if ($change === ChangeType::Added) {
            if ($t === 'method') {
                $class = $this->classOf($key);
                $info = $class === null ? null : $ctx->item('to', 'php-api', "class:$class");
                if ($class !== null && $ctx->item('from', 'php-api', "class:$class") === null) {
                    // a member of a class or interface that is itself new: nothing can implement or extend it yet
                    return $this->result([['php-api.method.added', null]], $type);
                }
                if (($info['attributes']['type'] ?? null) === 'interface') {
                    return $this->result([['php-api.interface.method-added', null]], $type);
                }
                if (($after['abstract'] ?? false) === true) {
                    return $this->result([['php-api.method.abstract-added', null]], $type);
                }
            }
            return $this->result([["php-api.$t.added", null]], $type);
        }
        if ($change === ChangeType::Removed) {
            if ($t === 'class' && $ctx->item('to', 'php-api', 'alias:' . substr($key, 6)) !== null) {
                return $this->result([['php-api.class.replaced-by-alias', null]], $type);
            }
            if ($t === 'method' && ($before['magic'] ?? false) === true) {
                // a docblock @method: no code to call or override, __call (DataObject getters) may still answer it
                return $this->result([['php-api.method.magic-removed', null]], $type);
            }
            return $this->result([["php-api.$t.removed", null]], $type);
        }
        // a docblock @method on both sides: only its documentation changed, no declared signature
        $magic = $t === 'method' && ($before['magic'] ?? false) === true && ($after['magic'] ?? false) === true;
        $constructor = $t === 'method' && str_ends_with($key, '::__construct') && !$this->mustMatch($key, $before, $after, $ctx);
        $applied = [];
        foreach ($deltas as $d) {
            $rule = $this->rule($t, $d);
            if ($magic && $rule !== 'php-api.member.doc-changed' && $rule !== 'php-api.member.moved-to-ancestor') {
                $rule = 'php-api.method.magic-changed';
            } elseif ($constructor && in_array($rule, self::CONSTRUCTOR_COMPATIBLE, true)) {
                $rule = 'php-api.method.constructor-compatible';
            }
            $applied[] = [$rule, $d];
        }
        return $this->result($applied, $type);
    }

    /** PHP compares a constructor with its parent's only when that one is abstract or comes from an interface. */
    private function mustMatch(string $key, ?array $before, ?array $after, DiffContext $ctx): bool
    {
        $class = $ctx->item('to', 'php-api', 'class:' . $this->classOf($key));
        return ($before['abstract'] ?? false) === true || ($after['abstract'] ?? false) === true || ($class['attributes']['type'] ?? null) === 'interface';
    }

    private function rule(string $t, Delta $d): string
    {
        $attr = $d->attribute();
        $flag = static fn (string $became): string => $d->after === true ? "php-api.$t.$became" : "php-api.$t.flag-relaxed";
        if ($d->type === 'inherited') {
            return 'php-api.member.moved-to-ancestor';
        }
        if (in_array($attr, ['api'], true)) {
            return $t === 'class' ? 'php-api.class.api-changed' : 'php-api.member.doc-changed';
        }
        if ($attr === 'deprecated') {
            $dep = $t === 'class' ? 'php-api.class.deprecated' : 'php-api.method.deprecated';
            return $d->before === null && $d->after !== null ? $dep : ($t === 'class' ? 'php-api.class.api-changed' : 'php-api.member.doc-changed');
        }
        return match ($t) {
            'class' => match ($attr) {
                'type' => 'php-api.class.type-changed',
                'enum_backing' => 'php-api.class.enum-backing-changed',
                'abstract' => $flag('became-abstract'),
                'final' => $flag('became-final'),
                'readonly' => $flag('became-readonly'),
                'extends' => 'php-api.class.parent-changed',
                'implements' => $d->before !== [] ? 'php-api.class.interface-removed' : 'php-api.class.interface-added',
                'traits' => 'php-api.class.traits-changed',
                default => 'php-api.class.attributes-changed',
            },
            'method' => match (true) {
                $d->type === 'param-added' => ($d->after['default'] ?? null) === null && !($d->after['variadic'] ?? false)
                    ? 'php-api.method.param-added-required' : 'php-api.method.param-added-optional',
                $d->type === 'param-removed' => 'php-api.method.param-removed',
                $d->type === 'param-renamed' => 'php-api.method.param-renamed',
                $d->type === 'param-changed' => match (substr($d->path, strrpos($d->path, '.') + 1)) {
                    'name' => 'php-api.method.param-renamed',
                    'type' => 'php-api.method.param-type-changed',
                    'default' => $d->after === null ? 'php-api.method.param-default-removed' : ($d->before === null ? 'php-api.method.param-default-added' : 'php-api.method.param-default-changed'),
                    'promoted' => 'php-api.method.param-promotion-changed',
                    default => 'php-api.method.param-byref-or-variadic-changed',
                },
                $attr === 'visibility' => $d->after === 'protected' ? 'php-api.method.visibility-narrowed' : 'php-api.method.visibility-widened',
                $attr === 'static' => 'php-api.method.static-changed',
                $attr === 'final' => $flag('became-final'),
                $attr === 'abstract' => $flag('became-abstract'),
                $attr === 'return_type', $attr === 'by_ref_return' => 'php-api.method.return-type-changed',
                $attr === 'doc_return_type' => 'php-api.member.doc-changed',
                default => 'php-api.method.attributes-changed',
            },
            'const' => match ($attr) {
                'value' => 'php-api.const.value-changed',
                'visibility' => $d->after === 'protected' ? 'php-api.const.visibility-narrowed' : 'php-api.const.flag-relaxed',
                'type' => 'php-api.const.type-changed',
                'final' => $flag('became-final'),
                default => 'php-api.member.doc-changed',
            },
            'case' => 'php-api.case.value-changed',
            'property' => match ($attr) {
                'type' => 'php-api.property.type-changed',
                'visibility' => $d->after === 'protected' ? 'php-api.property.visibility-narrowed' : 'php-api.property.flag-relaxed',
                'readonly' => $flag('became-readonly'),
                'static' => 'php-api.property.static-changed',
                'hooks' => 'php-api.property.hooks-changed',
                default => 'php-api.property.default-changed',
            },
            'alias' => 'php-api.alias.target-changed',
            default => throw new \LogicException("No php-api rule for $t.$attr"),
        };
    }

    private function classOf(string $key): ?string
    {
        if (!str_contains($key, '::')) {
            return null;
        }
        return substr($key, strpos($key, ':') + 1, strpos($key, '::') - strpos($key, ':') - 1);
    }
}
