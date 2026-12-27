<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use CodeSurface\Check\ExtensionFinding;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\PrettyPrinter\Standard;

/**
 * Hooks whose return value Magewire 3 ignores. Magewire 1 assigns what `updating`, `updated` and their per-property forms
 * return to the property; Magewire 3 calls them and drops the result. Reported are hooks of the extension's components, and
 * around and after plugins on hooks, that can return something else than the value they were given and do not assign it to
 * the property as well.
 */
final class HookReturns
{
    public const RULE = 'magewire.hook.return-ignored';

    private readonly Standard $printer;

    public function __construct(private readonly Hooks $hooks)
    {
        $this->printer = new Standard();
    }

    /** @return list<ExtensionFinding> */
    public function find(): array
    {
        $out = [];
        foreach ($this->hooks->all() as $h) {
            if ($h->plugin === 'before' || ($h->plugin === null && $h->argument(0) === null && !$this->hooks->declares($h))) {
                continue; // not a hook without a value and a property of that name: a getter such as updatedLabel()
            }
            // around: ($subject, $proceed, $value, …); after: ($subject, $result, …)
            $this->add($out, $h->component, $h->method, $h->file, $h->hook, $h->property, $h->subject(), [$h->plugin === 'after' ? $h->variable(1) : $h->argument(0)], $h->plugin === 'around' ? $h->variable(1) : null);
        }
        return array_values($out);
    }

    /**
     * @param array<string, ExtensionFinding> $out
     * @param string $class the component the hook is on
     * @param string $property the property in the hook's name, empty for the hook of all properties
     * @param string $component variable that holds the component
     * @param list<?string> $given variables that hold the value the method was given
     */
    private function add(array &$out, string $class, Stmt\ClassMethod $method, string $file, string $hook, string $property, string $component, array $given, ?string $proceed): void
    {
        /** @var list<Expr> $returns */
        $returns = [];
        /** @var array<string, list<Expr>> $assigned variable => what it is assigned */
        $assigned = [];
        /** @var array<string, true> $stored what the property is assigned, as code */
        $stored = [];
        Hooks::walk($method->stmts ?? [], function (Node $n) use (&$returns, &$assigned, &$stored, $component, $property): void {
            if ($n instanceof Stmt\Return_ && $n->expr !== null) {
                $returns[] = $n->expr;
            } elseif ($n instanceof Expr\Assign || $n instanceof Expr\AssignRef || $n instanceof Expr\AssignOp) {
                if ($n->var instanceof Expr\Variable && is_string($n->var->name)) {
                    $assigned[$n->var->name][] = $n instanceof Expr\Assign ? $n->expr : $n;
                } elseif ($n instanceof Expr\Assign && $n->var instanceof Expr\PropertyFetch && $this->isProperty($n->var, $component, $property)) {
                    for ($e = $n->expr; $e instanceof Expr\Assign; $e = $e->expr) {
                        $stored[$this->printer->prettyPrintExpr($e->var)] = true;
                    }
                    $stored[$this->printer->prettyPrintExpr($e)] = true;
                }
            } elseif (($n instanceof Expr\PreInc || $n instanceof Expr\PreDec || $n instanceof Expr\PostInc || $n instanceof Expr\PostDec) && $n->var instanceof Expr\Variable && is_string($n->var->name)) {
                $assigned[$n->var->name][] = $n;
            } elseif ($n instanceof Expr\List_ || $n instanceof Stmt\Foreach_) {
                // `[$value] = …` and `foreach (… as $value)`
                foreach ($n instanceof Stmt\Foreach_ ? [$n->valueVar, $n->keyVar] : array_map(static fn ($i) => $i?->value, $n->items) as $v) {
                    if ($v instanceof Expr\Variable && is_string($v->name)) {
                        $assigned[$v->name][] = $v;
                    }
                }
            }
        });
        $unchanged = function (Expr $e, int $depth = 0) use (&$unchanged, $assigned, $stored, $given, $proceed, $component, $property, $hook, $method): bool {
            if (isset($stored[$this->printer->prettyPrintExpr($e)])) {
                return true;
            }
            if ($e instanceof Expr\Ternary) {
                return $unchanged($e->if ?? $e->cond, $depth) && $unchanged($e->else, $depth);
            }
            if ($e instanceof Expr\BinaryOp\Coalesce) {
                // `$this->city ?? ''`: another value than the property's own only when that is null
                return $unchanged($e->left, $depth) && ($e->left instanceof Expr\PropertyFetch || $unchanged($e->right, $depth));
            }
            if ($e instanceof Expr\Cast) {
                return self::isTypeOf($e, $method, $e->expr) && $unchanged($e->expr, $depth);
            }
            if ($e instanceof Expr\Assign && $e->var instanceof Expr\PropertyFetch) {
                return $this->isProperty($e->var, $component, $property);
            }
            if ($e instanceof Expr\PropertyFetch) {
                // the property's own value; before the update it is the old one, so returning it refuses the change
                return $hook === 'updated' && $property !== '' && $this->isProperty($e, $component, $property);
            }
            if ($e instanceof Expr\FuncCall && $proceed !== null && $e->name instanceof Expr\Variable && $e->name->name === $proceed) {
                foreach ($e->args as $i => $arg) {
                    if (!$arg instanceof Node\Arg || !$arg->value instanceof Expr\Variable || !is_string($arg->value->name) || isset($assigned[$arg->value->name])
                        || (!$arg->unpack && $i === 0 && !in_array($arg->value->name, $given, true))) {
                        return false;
                    }
                }
                return true;
            }
            if ($e instanceof Expr\Variable && is_string($e->name)) {
                $values = $assigned[$e->name] ?? [];
                if ($values === []) {
                    return in_array($e->name, $given, true);
                }
                // `$result = $proceed($value); return $result;`
                return $depth < 3 && !in_array($e->name, $given, true) && array_filter($values, static fn (Expr $v): bool => $v instanceof Expr\AssignOp || $v === $e || !$unchanged($v, $depth + 1)) === [];
            }
            return false;
        };
        foreach ($returns as $r) {
            if ($unchanged($r)) {
                continue;
            }
            $name = $method->name->toString();
            $finding = new ExtensionFinding(self::RULE, 'possibly-breaking', $file, max(1, $method->name->getStartLine()),
                "$name() can return another value than it was given. Magewire 1 assigns that value to the property; Magewire 3 ignores it.",
                'Assign the value to the property as well; that works in both versions.', ['component' => ltrim($class, '\\'), 'hook' => $hook . $property, 'method' => $name]);
            $out[$finding->id()] = $finding;
            return;
        }
    }

    /** `$this->shipping_method` for updatedShippingMethod(); any property for updated(), and the first part for nested ones (`address.city`). */
    private function isProperty(Expr\PropertyFetch $e, string $component, string $property): bool
    {
        if (!$e->var instanceof Expr\Variable || $e->var->name !== $component) {
            return false;
        }
        return $property === '' || ($e->name instanceof Node\Identifier && Hooks::plain($e->name->toString()) === Hooks::plain($property));
    }

    /** A cast to the type the parameter already has changes nothing. */
    private static function isTypeOf(Expr\Cast $cast, Stmt\ClassMethod $method, Expr $value): bool
    {
        $type = match (true) {
            $cast instanceof Expr\Cast\String_ => 'string',
            $cast instanceof Expr\Cast\Int_ => 'int',
            $cast instanceof Expr\Cast\Bool_ => 'bool',
            $cast instanceof Expr\Cast\Double => 'float',
            $cast instanceof Expr\Cast\Array_ => 'array',
            default => null,
        };
        foreach ($method->params as $p) {
            if ($value instanceof Expr\Variable && $p->var instanceof Expr\Variable && $p->var->name === $value->name) {
                return $type !== null && $p->type instanceof Node\Identifier && $p->type->toLowerString() === $type;
            }
        }
        return false;
    }
}
