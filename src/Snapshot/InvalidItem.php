<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

final class InvalidItem extends \RuntimeException
{
    public static function for(Item $item, string $rule): self
    {
        return new self(sprintf('[%s] %s: %s', $item->kind->value, $item->key, $rule));
    }
}
