<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Source\VersionSource;

/**
 * Builds missing diff endpoints with the normal build pipeline into the current generation.
 */
final class PipelineEndpointBuilder implements EndpointBuilder
{
    /** @var list<string> "package version" built by this instance */
    public array $built = [];

    /** @param callable(string $package): VersionSource $sources */
    public function __construct(private readonly BuildPipeline $pipeline, private $sources)
    {
    }

    public function ensure(string $package, string $version): void
    {
        try {
            $this->pipeline->build($package, $version, ($this->sources)($package));
            $this->built[] = "$package $version";
        } catch (\CodeSurface\Snapshot\SnapshotExists) {
            // built by another process while this one waited for the store lock
        }
    }
}
