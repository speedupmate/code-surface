<?php

declare(strict_types=1);

namespace CodeSurface\Source;

/** A source that can read and search the code of a package version without unpacking it. */
interface CodeSearch
{
    /** A file of the package, by its path in a surface; null when the version does not have it. */
    public function code(string $package, string $version, string $path): ?string;

    /** @return list<string> PHP files of the package that contain the word */
    public function filesWith(string $package, string $version, string $word): array;
}
