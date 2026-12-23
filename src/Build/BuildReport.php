<?php

declare(strict_types=1);

namespace CodeSurface\Build;

final class BuildReport
{
    /**
     * @param array{json: string, md: ?string} $paths
     * @param array<string, int> $counts kind => items
     * @param array<string, array<string, int>> $diagnostics extractor => counters
     */
    public function __construct(public readonly array $paths, public readonly array $counts, public readonly array $diagnostics)
    {
    }
}
