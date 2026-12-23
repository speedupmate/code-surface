<?php

declare(strict_types=1);

namespace CodeSurface\Parse\Php;

use PhpParser\Node\Stmt;

final class ParsedFile
{
    /** @param list<Stmt>|null $stmts null when the file failed to parse */
    public function __construct(
        public readonly string $path,
        public readonly ?array $stmts,
        public readonly ?string $error = null,
    ) {
    }

    public function ok(): bool
    {
        return $this->stmts !== null;
    }
}
