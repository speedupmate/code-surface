<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\DiffService;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Store\StoreCatalog;

/**
 * State of one CheckService::run(): the extension, its usages, and the packages checked so far. Only the
 * check service reads and writes it, step by step.
 *
 * @internal
 */
final class CheckRun
{
    /** @var array<int, RawUsage> */
    public array $raws = [];
    /** @var list<Range> */
    public array $ranges = [];
    /** @var list<array{0: Range, 1: string, 2: array<string, mixed>}> range, diff.json, Checker result */
    public array $runs = [];
    /** @var array<int, true> raw usages some package resolved */
    public array $matched = [];
    /** @var array<string, string> lower FQCN => FQCN of the checked packages' snapshots */
    public array $checkedClasses = [];
    /** @var list<string> the folder is a theme: packages of its parent theme, the theme itself first (Theme::parentPackages) */
    public array $parentPackages = [];
    /** @var array<int, true> template overrides whose original is the parent theme's */
    public array $fromParent = [];
    public ?ExtractionContext $ctx = null;
    public ?PhpUsages $phpUsages = null;
    public ?RangeResolver $rangeResolver = null;
    public ?DiffService $diffService = null;

    /** @param array<string, mixed> $composer */
    public function __construct(
        public readonly string $folder,
        public readonly array $composer,
        public readonly string $name,
        public readonly string $relPath,
        public readonly ?string $commit,
        public readonly SourceResolver $resolver,
        public readonly StoreCatalog $catalog,
        public readonly ?Theme $theme = null,
    ) {
    }

    /**
     * The usages to check a package with. An overridden template has one original: the parent theme's, else the module's.
     * So a theme that is not the parent gets none of them, and the other packages none that the parent theme has.
     *
     * @return array<int, RawUsage>
     */
    public function rawsFor(string $package): array
    {
        $parent = $this->parentPackages[0] ?? null;
        if ($package === $parent) {
            return $this->raws;
        }
        $themes = array_map(static fn (array $p): string => $p[0], \CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->themes()));
        $isTheme = in_array($package, $themes, true);
        return array_filter($this->raws, fn (RawUsage $r, int $n): bool => $r->how !== 'template-override' || (!$isTheme && !isset($this->fromParent[$n])), ARRAY_FILTER_USE_BOTH);
    }

    /** @return list<string> */
    public function requires(): array
    {
        return array_keys((array) ($this->composer['require'] ?? []));
    }

    /** @return list<string> */
    public function packages(): array
    {
        return array_map(static fn (Range $r): string => $r->package, $this->ranges);
    }
}
