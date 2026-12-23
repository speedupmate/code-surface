<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Package\FileSelector;
use CodeSurface\Package\PackageMetadataReader;
use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Support\Paths;

/**
 * A version materialised in a temp folder outside the application. release() deletes it; a shutdown
 * handler deletes any folder this process created and did not release.
 */
final class MaterialisedVersion
{
    /** @var array<string, true> */
    private static array $live = [];
    private static bool $handlerRegistered = false;

    public function __construct(
        public readonly string $tempDir,
        public readonly string $root,
        public readonly string $package,
        public readonly string $version,
        public readonly string $sourceType,
        public readonly string $commit,
        public readonly string $treeHash,
        /** @var array<string, mixed> extra fields of the header's source block (core: url, package_version, …) */
        public array $extra = [],
    ) {
        self::track($tempDir);
    }

    public static function track(string $tempDir): void
    {
        self::$live[$tempDir] = true;
        if (!self::$handlerRegistered) {
            self::$handlerRegistered = true;
            register_shutdown_function(self::releaseAll(...));
        }
    }

    public static function untrack(string $tempDir): void
    {
        unset(self::$live[$tempDir]);
    }

    public static function releaseAll(): void
    {
        foreach (array_keys(self::$live) as $dir) {
            Paths::removeDir($dir);
            unset(self::$live[$dir]);
        }
    }

    public function tree(FileSelector $selector): PackageTree
    {
        return PackageTree::fromDirectory(
            $this->root,
            $selector,
            fn (string $root, array $files) => (new PackageMetadataReader())->read($root, $files, $this->version),
        );
    }

    public function sourceBlock(): Obj
    {
        return new Obj(['commit' => $this->commit, 'ref' => $this->version, 'tree' => $this->treeHash, 'type' => $this->sourceType] + $this->extra);
    }

    public function release(): void
    {
        Paths::removeDir($this->tempDir);
        self::untrack($this->tempDir);
    }
}
