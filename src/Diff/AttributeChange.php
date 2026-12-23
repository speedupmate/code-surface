<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;

final class AttributeChange
{
    public function __construct(
        public readonly string $path,
        public readonly mixed $before,
        public readonly mixed $after,
        public readonly string $rule,
    ) {
    }

    public function toObj(): Obj
    {
        return new Obj(['after' => $this->after, 'before' => $this->before, 'path' => $this->path, 'rule' => $this->rule]);
    }
}
