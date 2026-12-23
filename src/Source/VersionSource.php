<?php

declare(strict_types=1);

namespace CodeSurface\Source;

interface VersionSource
{
    public function materialise(string $package, string $version): MaterialisedVersion;

    /** @return list<string> version-sorted tags */
    public function tags(): array;

    /** Contents of a file at a tag (read-only `git show`), or null when absent. */
    public function file(string $tag, string $path): ?string;
}
