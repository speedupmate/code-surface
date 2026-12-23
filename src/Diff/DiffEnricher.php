<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/** Adds docs links or coverage to a diff document after differencing. */
interface DiffEnricher
{
    public function enrich(DiffDocument $doc): void;
}
