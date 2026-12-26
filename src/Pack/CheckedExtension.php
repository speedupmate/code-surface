<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

use CodeSurface\Extractor\ExtractionContext;

/** An extension and one range it is checked against, as a pack's extensionFindings() sees them. */
final class CheckedExtension
{
    /**
     * @param array<string, string> $requiresFrom what the package requires in the from-version
     * @param array<string, string> $requiresTo
     * @param list<string> $packages every package of the check
     * @param list<array{target: string, plugin: string}> $plugins plugins the extension declares: intercepted class, plugin class
     * @param \Closure(string $kind, string $key): bool $has
     */
    public function __construct(
        public readonly ExtractionContext $code,
        public readonly string $package,
        public readonly string $from,
        public readonly string $to,
        public readonly array $requiresFrom,
        public readonly array $requiresTo,
        public readonly array $packages,
        public readonly array $plugins,
        private readonly \Closure $has,
    ) {
    }

    /** Whether a package of the check has this item, in the from- or the to-version. */
    public function has(string $kind, string $key): bool
    {
        return ($this->has)($kind, $key);
    }
}
