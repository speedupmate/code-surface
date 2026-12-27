<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Check\ExtensionFinding;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Update hooks that get other arguments in Magewire 3:
 *
 * - `updating` and `updated`: Magewire 1 passes the value, then the property; Magewire 3 the property, then the value;
 * - their per-property forms: Magewire 1 passes the property's name second; Magewire 3 null, or the rest of a nested path.
 *
 * Reported are hooks and plugins on hooks that use such an argument other than to hand it on or to return the value.
 */
final class HookArguments
{
    public const RULE = 'magewire.hook.arguments-changed';

    public function __construct(private readonly Hooks $hooks)
    {
    }

    /** @return list<ExtensionFinding> */
    public function find(): array
    {
        $out = [];
        foreach ($this->hooks->all() as $h) {
            $name = $h->method->name->toString();
            [$message, $fix] = $h->property === '' ? $this->order($h) : $this->propertyName($h);
            if ($message === null) {
                continue;
            }
            $finding = new ExtensionFinding(self::RULE, 'possibly-breaking', $h->file, max(1, $h->method->name->getStartLine()), "$name() $message", $fix,
                ['component' => ltrim($h->component, '\\'), 'hook' => $h->hook . $h->property, 'method' => $name, 'argument' => $h->property === '' ? 'order' : 'name']);
            $out[$finding->id()] = $finding;
        }
        return array_values($out);
    }

    /** @return array{0: ?string, 1: ?string} message and fix */
    private function order(Hook $h): array
    {
        $names = [$h->argument(0), $h->argument(1)];
        if ($this->hooks->optsIn($h->component) || (preg_match('~^(prop|name|field|key|path|fullPath)~i', (string) $names[0]) === 1 && preg_match('~val~i', (string) $names[1]) === 1)
            || !$this->uses($h, $names)) {
            return [null, null];
        }
        return ['uses its arguments in the order of Magewire 1: the value, then the property. Magewire 3 passes the property first, then the value.',
            'Swap the parameters once only Magewire 3 is supported; for both versions, use a hook per property, such as updatedCity($value): its first argument is the value in both.'];
    }

    /** @return array{0: ?string, 1: ?string} message and fix */
    private function propertyName(Hook $h): array
    {
        $second = $h->argument(1);
        $param = $h->method->params[$h->place(1)] ?? null;
        if ($second === null || $param === null || $param->variadic || ($h->plugin === null && !$this->hooks->declares($h, true))) {
            return [null, null];
        }
        $fix = 'The hook is for one property: use its name, instead of the second argument.';
        if ($param->type !== null && !self::allowsNull($param)) {
            return ['has a second parameter that does not accept null. Magewire 1 passes the name of the property; Magewire 3 passes null, or the rest of the path for a nested property: PHP then throws a TypeError.', $fix];
        }
        return $this->uses($h, [$second])
            ? ['uses its second argument. Magewire 1 passes the name of the property; Magewire 3 passes null, or the rest of the path for a nested property.', $fix]
            : [null, null];
    }

    private static function allowsNull(Node\Param $p): bool
    {
        if ($p->default instanceof Expr\ConstFetch && $p->default->name->toLowerString() === 'null') {
            return true;
        }
        $types = $p->type instanceof Node\UnionType ? $p->type->types : [$p->type];
        foreach ($types as $t) {
            if ($t instanceof Node\NullableType || ($t instanceof Node\Identifier && in_array($t->toLowerString(), ['null', 'mixed'], true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the method does something with one of its arguments, besides returning it or passing all on in their places.
     *
     * @param list<?string> $variables
     */
    private function uses(Hook $h, array $variables): bool
    {
        $variables = array_filter($variables, static fn (?string $v): bool => $v !== null);
        /** @var array<int, true> $handedOn occurrences that keep their place */
        $handedOn = [];
        $used = false;
        $proceed = $h->plugin === 'around' ? $h->variable(1) : null;
        $keep = static function (array $values, int $from) use (&$handedOn, $h): void {
            foreach (array_values($values) as $n => $value) {
                if ($value instanceof Expr\Variable && $n >= $from && $value->name === $h->argument($n - $from)) {
                    $handedOn[spl_object_id($value)] = true;
                }
            }
        };
        $body = $h->method->stmts ?? [];
        Hooks::walk($body, static function (Node $n) use (&$handedOn, $keep, $h, $proceed): void {
            if ($n instanceof Stmt\Return_ && $n->expr instanceof Expr\Variable) {
                $handedOn[spl_object_id($n->expr)] = true;
            } elseif ($n instanceof Stmt\Return_ && $n->expr instanceof Expr\Array_ && $h->plugin === 'before') {
                $keep(array_map(static fn (Node\ArrayItem $i): Expr => $i->value, $n->expr->items), 0);
            } elseif ($n instanceof Expr\FuncCall && $n->name instanceof Expr\Variable && $proceed !== null && $n->name->name === $proceed) {
                $keep(array_map(static fn (Node\Arg|Node\VariadicPlaceholder $a): ?Expr => $a instanceof Node\Arg ? $a->value : null, $n->args), 0);
            } elseif ($n instanceof Expr\StaticCall && $n->class instanceof Node\Name && $n->class->toLowerString() === 'parent' && $n->name instanceof Node\Identifier
                && strcasecmp($n->name->toString(), $h->method->name->toString()) === 0) {
                $keep(array_map(static fn (Node\Arg|Node\VariadicPlaceholder $a): ?Expr => $a instanceof Node\Arg ? $a->value : null, $n->args), $h->place(0));
            }
        });
        // also inside closures and arrow functions
        foreach ((new \PhpParser\NodeFinder())->find($body, static fn (Node $n): bool => $n instanceof Expr\Variable || $n instanceof Expr\FuncCall) as $n) {
            if ($n instanceof Expr\Variable) {
                $used = $used || (is_string($n->name) && in_array($n->name, $variables, true) && !isset($handedOn[spl_object_id($n)]));
            } elseif ($n instanceof Expr\FuncCall && $n->name instanceof Node\Name) {
                $used = $used || in_array($n->name->toLowerString(), ['func_get_args', 'func_get_arg'], true);
            }
        }
        return $used;
    }
}
