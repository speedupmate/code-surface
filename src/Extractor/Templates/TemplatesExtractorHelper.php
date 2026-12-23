<?php

declare(strict_types=1);

namespace CodeSurface\Extractor\Templates;

use CodeSurface\Parse\Php\CallArgs;
use PhpParser\Node;
use PhpParser\Node\Expr;

final class TemplatesExtractorHelper
{
    /** FQCN when the expression is $viewModels->require(X::class) or ->require('X'), else null. */
    public static function viewModelOf(Node $e): ?string
    {
        if (!($e instanceof Expr\MethodCall || $e instanceof Expr\NullsafeMethodCall)
            || !$e->var instanceof Expr\Variable || $e->var->name !== 'viewModels'
            || !$e->name instanceof Node\Identifier || $e->name->toLowerString() !== 'require') {
            return null;
        }
        $arg = CallArgs::of($e)[0]->value ?? null;
        if ($arg instanceof Node\Scalar\String_) {
            return ltrim($arg->value, '\\');
        }
        if ($arg instanceof Expr\ClassConstFetch && $arg->class instanceof Node\Name && $arg->name instanceof Node\Identifier
            && $arg->name->toLowerString() === 'class') {
            return $arg->class->toString();
        }
        return null;
    }
}
