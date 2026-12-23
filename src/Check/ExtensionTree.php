<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\PackageMetadataReader;
use CodeSurface\Package\PackageTree;

/** The extension folder as a read-only tree with the shared parse services. */
final class ExtensionTree
{
    public static function context(string $folder): ExtractionContext
    {
        $real = realpath($folder);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("Not an extension folder: $folder");
        }
        $tree = PackageTree::fromDirectory($real, PackageConfig::load()->selectorFor(''), static fn (string $root, array $files) => (new PackageMetadataReader())->read($root, $files, 'working-tree'));
        return new ExtractionContext($tree, new \ArrayObject(), [], [], new Diagnostics());
    }
}
