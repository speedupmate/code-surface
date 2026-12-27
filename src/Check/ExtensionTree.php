<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Package\FileSelector;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\PackageMetadataReader;
use CodeSurface\Package\PackageTree;

/** The extension folder as a read-only tree with the shared parse services. */
final class ExtensionTree
{
    /** Tests in other places than a package's default ones. A stub of a Magento class in them would pass for the extension's own class. */
    private const TESTS = ['test/**', 'src/test/**', '**/tests/**', '**/Test/Unit/**', '**/Test/Integration/**', '**/Test/Mftf/**', '**/Test/Api/**'];

    public static function context(string $folder): ExtractionContext
    {
        $real = realpath($folder);
        if ($real === false || !is_dir($real)) {
            throw new \InvalidArgumentException("Not an extension folder: $folder");
        }
        $tree = PackageTree::fromDirectory($real, new FileSelector([...PackageConfig::load()->selectorFor('')->excludes(), ...self::TESTS]), static fn (string $root, array $files) => (new PackageMetadataReader())->read($root, $files, 'working-tree'));
        return new ExtractionContext($tree, new \ArrayObject(), [], [], new Diagnostics());
    }
}
