<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;

/** A class of the checked extension, as a pack's phpUsages() and ownCall() see it. */
final class PhpClass
{
    /**
     * @param string|null $external nearest ancestor outside the extension
     * @param \Closure(Expr): ?string $eventName
     * @param \Closure(string $how, string $target, \CodeSurface\Diff\Usage $usage, string $file, \PhpParser\Node $node, array<string, mixed> $extra): void $add
     */
    public function __construct(
        public readonly Stmt\ClassLike $node,
        public readonly ?string $external,
        public readonly string $file,
        private readonly \Closure $eventName,
        private readonly \Closure $add,
    ) {
    }

    /** The static name an expression gives (literals, constants, `prefix*`), or null when it is dynamic. */
    public function eventName(Expr $e): ?string
    {
        return ($this->eventName)($e);
    }

    /** @param array<string, mixed> $extra */
    public function add(string $how, string $target, \CodeSurface\Diff\Usage $usage, \PhpParser\Node $node, array $extra = []): void
    {
        ($this->add)($how, $target, $usage, $this->file, $node, $extra);
    }
}
