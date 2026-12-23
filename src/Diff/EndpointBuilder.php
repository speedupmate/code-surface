<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/** Builds a missing endpoint snapshot into the current generation. */
interface EndpointBuilder
{
    public function ensure(string $package, string $version): void;
}
