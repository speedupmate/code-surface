<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

final class ExtractorRef
{
    public function __construct(public readonly string $id, public readonly int $version)
    {
    }
}
