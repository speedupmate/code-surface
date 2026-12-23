<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Support;

use CodeSurface\Parse\Php\CallArgs;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\ClassInfo;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/**
 * Static event names from PHP expressions:
 * - 'literal'                       => literal
 * - 'prefix' . $x                   => prefix*
 * - "prefix{$x}"                    => prefix*
 * - sprintf('%s_saved', $type)      => *_saved (each conversion becomes *)
 * - self::EVENT / Own\Class::EVENT  => the constant's literal value, resolved in the package
 * Anything else is null (dynamic).
 */
final class EventNames
{
    public function __construct(private readonly ClassIndex $index)
    {
    }

    public function resolve(Expr $e, ?ClassInfo $scope): ?string
    {
        $name = $this->eval($e, $scope, true);
        if ($name === null || $name === '' || $name === '*') {
            return null;
        }
        return (string) preg_replace('~\*{2,}~', '*', $name);
    }

    private function eval(Expr $e, ?ClassInfo $scope, bool $top): ?string
    {
        if ($e instanceof Node\Scalar\String_) {
            return $e->value;
        }
        if ($e instanceof Expr\BinaryOp\Concat) {
            $l = $this->eval($e->left, $scope, false);
            $r = $this->eval($e->right, $scope, false);
            if ($l === null) {
                return null;
            }
            return $l . ($r ?? '*');
        }
        if ($e instanceof Node\Scalar\InterpolatedString) {
            $out = '';
            foreach ($e->parts as $p) {
                $out .= $p instanceof Node\InterpolatedStringPart ? $p->value : '*';
            }
            return $out;
        }
        if ($e instanceof Expr\FuncCall && $e->name instanceof Node\Name && strtolower($e->name->getLast()) === 'sprintf'
            && ($fmt = CallArgs::of($e)[0]->value ?? null) instanceof Node\Scalar\String_) {
            return (string) preg_replace('~%(?:\d+\$)?[-+ 0\'.\d]*[bcdeEfFgGosuxX]~', '*', str_replace('%%', '%', $fmt->value));
        }
        if ($e instanceof Expr\ClassConstFetch && $e->name instanceof Node\Identifier && $e->class instanceof Node\Name) {
            $class = $e->class->toLowerString();
            $info = in_array($class, ['self', 'static'], true) ? $scope : ($class === 'parent' ? null : $this->index->get($e->class->toString()));
            return $info === null ? null : $this->constant($info, $e->name->toString());
        }
        return $top ? null : null;
    }

    private function constant(ClassInfo $info, string $name): ?string
    {
        $chain = [$info, ...$this->index->ancestors($info->fqcn)['chain']];
        foreach ($chain as $c) {
            foreach ($c->node->stmts as $stmt) {
                if ($stmt instanceof Stmt\ClassConst) {
                    foreach ($stmt->consts as $const) {
                        if ($const->name->toString() === $name) {
                            return $const->value instanceof Node\Scalar\String_ ? $const->value->value : null;
                        }
                    }
                }
            }
        }
        return null;
    }
}
