<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\CallLike;

/**
 * The arguments of a call. `foo(...)` and `foo(?, 1)` create a closure and do not call anything yet: they have none.
 * (The parser's own getArgs() fails on them.)
 */
final class CallArgs
{
    /** @return array<int, Arg> */
    public static function of(Node $call): array
    {
        return $call instanceof CallLike && !$call->isPartialFunctionApplication() ? $call->getArgs() : [];
    }
}
