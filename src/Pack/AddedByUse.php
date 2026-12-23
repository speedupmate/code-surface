<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

/**
 * A package extensions use without requiring it. A check adds it when usages match only its snapshot; its range starts
 * in the release line (major.minor) of the sibling package that extensions do require.
 */
final class AddedByUse
{
    public function __construct(
        public readonly string $package,
        /** The package as people read it, e.g. `default theme` */
        public readonly string $name,
        /** Sibling package whose constraint and lines also hold for this one */
        public readonly string $lineOf,
        /** That package, e.g. `theme module` */
        public readonly string $lineOfName,
        /** What a line is called, e.g. `theme line` */
        public readonly string $lineName,
    ) {
    }
}
