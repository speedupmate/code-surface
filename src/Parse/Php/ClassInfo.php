<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use PhpParser\Node\Stmt\ClassLike;

final class ClassInfo
{
    /**
     * @param 'class'|'interface'|'trait'|'enum' $type
     * @param list<string> $interfaces implemented interfaces (classes, enums) or extended interfaces (interfaces)
     * @param list<string> $traits
     */
    public function __construct(
        public readonly string $fqcn,
        public readonly string $type,
        public readonly string $file,
        public readonly ClassLike $node,
        public readonly ?string $parent,
        public readonly array $interfaces,
        public readonly array $traits,
    ) {
    }
}
