<?php

declare(strict_types=1);

namespace CodeSurface\Source;

/**
 * A local clone of the shop (read only, git archive). With a fallback, versions the clone lacks come from
 * the package's sources repo (without one, the surfaces repos): a fork clone (shop-square's Magewire, acme/magewire, newest tag 3.7.2) still
 * gives the installed 3.8.1. The tags are the clone's and the sources repo's together.
 */
final class ClonePathSource implements VersionSource, CodeSearch
{
    /** @var list<string>|null */
    private ?array $cloneTags = null;

    public function __construct(private readonly LocalCloneSource $source, public readonly string $clone, public readonly SourcesRepoSource|SurfacesSource|null $fallback = null)
    {
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        if ($this->fromFallback($version)) {
            return $this->fallback->materialise($package, $version);
        }
        return $this->source->materialise($this->clone, $package, $version);
    }

    public function file(string $tag, string $path): ?string
    {
        if ($this->fromFallback($tag)) {
            return $this->fallback->file($tag, $path);
        }
        return (new GitReader($this->clone))->tryRun('show', "refs/tags/$tag:$path");
    }

    public function code(string $package, string $version, string $path): ?string
    {
        return $this->file($version, $path);
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        if ($this->fromFallback($version)) {
            return $this->fallback instanceof CodeSearch ? $this->fallback->filesWith($package, $version, $word) : [];
        }
        return (new GitReader($this->clone))->filesWith("refs/tags/$version", $word);
    }

    public function tags(): array
    {
        $fallback = $this->fallback?->tags() ?? [];
        if ($fallback === []) {
            return $this->cloneTags();
        }
        return VersionSorter::sort(array_values(array_unique([...$this->cloneTags(), ...$fallback])));
    }

    /** @return list<string> the clone's own tags */
    public function cloneTags(): array
    {
        return $this->cloneTags ??= $this->source->tags($this->clone);
    }

    /** Whether a version is read from the sources repo: the clone has no such tag and the sources repo has it. */
    public function fromFallback(string $version): bool
    {
        return $this->fallback !== null && !in_array($version, $this->cloneTags(), true) && in_array($version, $this->fallback->tags(), true);
    }
}
