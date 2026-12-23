<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\PhpApi;

use CodeSurface\Parse\Php\CallArgs;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Resolves the "alias map" pattern: class_alias($map[$name], $name) inside a function or
 * closure whose map is built from literals in the same scope:
 *   $map = ['Old\Name' => New\Name::class, ...];
 *   $map['Old\Other'] = New\Other::class;
 *   foreach (['A', 'B'] as $x) { $map['Old\\' . $x . 'Exception'] = New\Base::class; }
 * Anything not statically evaluable is ignored (and counted by the caller).
 */
final class AliasMapResolver
{
    /** @return array<string, string>|null alias => target, or null when the call does not follow the pattern */
    public static function resolve(Expr\FuncCall $call): ?array
    {
        $args = CallArgs::of($call);
        if (count($args) < 2 || !$args[0]->value instanceof Expr\ArrayDimFetch || !$args[1]->value instanceof Expr\Variable) {
            return null;
        }
        $dim = $args[0]->value;
        if (!$dim->var instanceof Expr\Variable || !is_string($dim->var->name) || !$dim->dim instanceof Expr\Variable
            || $dim->dim->name !== $args[1]->value->name) {
            return null;
        }
        $mapName = $dim->var->name;
        $scope = $call->getAttribute('parent');
        while ($scope !== null && !$scope instanceof Expr\Closure && !$scope instanceof Stmt\Function_
            && !$scope instanceof Stmt\ClassMethod && !$scope instanceof Expr\ArrowFunction) {
            $scope = $scope->getAttribute('parent');
        }
        if ($scope === null) {
            return null;
        }
        $map = [];
        $finder = new NodeFinder();
        /** @var list<Expr\Assign> $assigns */
        $assigns = $finder->findInstanceOf($scope->getStmts() ?? [], Expr\Assign::class);
        foreach ($assigns as $assign) {
            $target = $assign->var;
            if ($target instanceof Expr\Variable && $target->name === $mapName && $assign->expr instanceof Expr\Array_) {
                foreach ($assign->expr->items as $item) {
                    $k = $item?->key !== null ? self::string($item->key, []) : null;
                    $v = $item !== null ? self::string($item->value, []) : null;
                    if ($k !== null && $v !== null) {
                        $map[$k] = $v;
                    }
                }
            } elseif ($target instanceof Expr\ArrayDimFetch && $target->var instanceof Expr\Variable
                && $target->var->name === $mapName && $target->dim !== null) {
                foreach (self::loopBindings($assign) as $bindings) {
                    $k = self::string($target->dim, $bindings);
                    $v = self::string($assign->expr, $bindings);
                    if ($k !== null && $v !== null) {
                        $map[$k] = $v;
                    }
                }
            }
        }
        $out = [];
        foreach ($map as $alias => $target) {
            $out[ltrim($alias, '\\')] = ltrim($target, '\\');
        }
        ksort($out, SORT_STRING);
        return $out === [] ? null : $out;
    }

    /** @return list<array<string, string>> variable bindings for each iteration of enclosing literal foreach loops */
    private static function loopBindings(Node $node): array
    {
        $sets = [[]];
        $p = $node->getAttribute('parent');
        while ($p !== null && !$p instanceof Expr\Closure && !$p instanceof Stmt\Function_ && !$p instanceof Stmt\ClassMethod) {
            if ($p instanceof Stmt\Foreach_ && $p->keyVar === null && $p->valueVar instanceof Expr\Variable
                && is_string($p->valueVar->name) && $p->expr instanceof Expr\Array_) {
                $values = [];
                foreach ($p->expr->items as $item) {
                    $v = $item !== null ? self::string($item->value, []) : null;
                    if ($v === null) {
                        return [];
                    }
                    $values[] = $v;
                }
                $next = [];
                foreach ($sets as $set) {
                    foreach ($values as $v) {
                        $next[] = $set + [$p->valueVar->name => $v];
                    }
                }
                $sets = $next;
            }
            $p = $p->getAttribute('parent');
        }
        return $sets;
    }

    /** @param array<string, string> $bindings */
    private static function string(Expr $e, array $bindings): ?string
    {
        if ($e instanceof Node\Scalar\String_) {
            return $e->value;
        }
        if ($e instanceof Expr\BinaryOp\Concat) {
            $l = self::string($e->left, $bindings);
            $r = self::string($e->right, $bindings);
            return $l !== null && $r !== null ? $l . $r : null;
        }
        if ($e instanceof Expr\Variable && is_string($e->name) && isset($bindings[$e->name])) {
            return $bindings[$e->name];
        }
        if ($e instanceof Expr\ClassConstFetch && $e->class instanceof Node\Name && $e->name instanceof Node\Identifier
            && $e->name->toLowerString() === 'class' && !$e->class->isSpecialClassName()) {
            return $e->class->toString();
        }
        return null;
    }
}
