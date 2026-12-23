<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

final class InvalidDiff extends \RuntimeException
{
    public static function for(DiffItem $item, string $rule): self
    {
        return new self(sprintf('[%s] %s: %s', $item->kind->value, $item->key, $rule));
    }
}
