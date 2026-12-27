<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Source\CodeSearch;
use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Source\VersionSource;

/** The files of a package's versions, in memory. */
final class MemorySource implements VersionSource, CodeSearch
{
    /** @param array<string, array<string, string>> $files */
    public function __construct(private readonly array $files)
    {
    }

    public function code(string $package, string $version, string $path): ?string
    {
        return $this->files[$version][$path] ?? null;
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        return array_keys(array_filter($this->files[$version], static fn (string $c): bool => str_contains($c, $word)));
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        throw new \LogicException('nothing is unpacked');
    }

    public function tags(): array
    {
        return array_keys($this->files);
    }

    public function file(string $tag, string $path): ?string
    {
        return null;
    }
}
