<?php

declare(strict_types=1);

namespace CodeSurface\Pack\Magewire;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** An update hook of a component, or a plugin on one. */
final class Hook
{
    public function __construct(
        /** The component the hook is on */
        public readonly string $component,
        public readonly Stmt\ClassMethod $method,
        public readonly string $file,
        /** `updating` or `updated` */
        public readonly string $hook,
        /** The property in the hook's name, empty for the hook of all properties */
        public readonly string $property,
        /** `before`, `around` or `after`; null for the hook itself */
        public readonly ?string $plugin,
    ) {
    }

    /** Variable that holds the component. */
    public function subject(): string
    {
        return $this->plugin === null ? 'this' : $this->variable(0) ?? 'subject';
    }

    /** Place of the hook's own argument in the method's parameters: a plugin gets the component first, then $proceed or the result. */
    public function place(int $argument): int
    {
        return $argument + match ($this->plugin) {
            null => 0,
            'before' => 1,
            default => 2,
        };
    }

    /** Variable that holds an argument of the hook. */
    public function argument(int $n): ?string
    {
        return $this->variable($this->place($n));
    }

    public function variable(int $n): ?string
    {
        $v = $this->method->params[$n]->var ?? null;
        return $v instanceof Expr\Variable && is_string($v->name) ? $v->name : null;
    }
}
