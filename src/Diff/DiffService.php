<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Store\StoreCatalog;

/**
 * Orchestrates one diff: snapshots from the catalog (built on demand by an EndpointBuilder when given),
 * differ, optional enrichers (docs links, coverage), writer.
 */
final class DiffService
{
    /** @param list<DiffEnricher> $enrichers */
    public function __construct(
        private readonly StoreCatalog $catalog,
        private readonly RuleBook $rules,
        private readonly ?EndpointBuilder $builder = null,
        private readonly array $enrichers = [],
        private readonly ?\CodeSurface\Package\PackageConfig $packages = null,
        /** Locks diff writes into the store; null: no locking */
        private readonly ?\CodeSurface\Store\StoreLock $lock = null,
    ) {
    }

    /** @return array{json: string, md: string} */
    public function diff(string $package, string $from, string $to, ?string $outDir = null): array
    {
        $write = function () use ($package, $from, $to, $outDir): array {
            $dir = $outDir ?? $this->catalog->diffDir($package, $from, $to);
            if ($outDir === null && file_exists("$dir/diff.json")) {
                if (!self::incomplete("$dir/diff.json") || !is_writable($dir)) {
                    throw new DiffExists("A diff already exists in $dir; diffs are never overwritten (use --out to compare).");
                }
                // the one exception: a diff whose compat layer could not be resolved (coverage unknown) is rebuilt, so
                // fixing the sources (`clones fetch-tags`) brings coverage back (shared core stores are not writable)
                @unlink("$dir/diff.json");
                @unlink("$dir/diff.md");
            }
            $doc = $this->document($package, $from, $to);
            return (new DiffWriter($this->rules))->write($dir, $doc);
        };
        return $outDir !== null || $this->lock === null ? $write() : $this->lock->run("diff:$package@$from..$to", $write);
    }

    /** Whether a stored diff was written without its compat layer (`coverage.unresolved`) and may get it now. */
    public static function incomplete(string $diffJson): bool
    {
        $d = json_decode((string) @file_get_contents($diffJson), true);
        return is_array($d) && is_array($d['coverage'] ?? null) && isset($d['coverage']['unresolved'])
            && !CoverageUnknown::stillHolds((string) $d['coverage']['unresolved']);
    }

    /** A snapshot in the store, built when missing (core-store build of a package in one release only). */
    public function ensureSnapshot(string $package, string $version): void
    {
        if (!$this->catalog->has($package, $version)) {
            $this->builder?->ensure($package, $version);
        }
    }

    /** The diff in the store, built when missing; a diff another process wrote meanwhile is used as it is. */
    public function ensure(string $package, string $from, string $to): void
    {
        $file = $this->catalog->diffDir($package, $from, $to) . '/diff.json';
        if (is_file($file) && !self::incomplete($file)) {
            return;
        }
        try {
            $this->diff($package, $from, $to);
        } catch (DiffExists) {
        }
    }

    public function document(string $package, string $from, string $to): DiffDocument
    {
        foreach ([$from, $to] as $v) {
            if (!$this->catalog->has($package, $v)) {
                if ($this->builder === null) {
                    throw new \RuntimeException("No snapshot of $package $v in generation b{$this->catalog->generation()}");
                }
                $this->builder->ensure($package, $v);
            }
        }
        $packages = $this->packages;
        $doc = (new Differ($this->rules, $packages === null ? null : static fn (string $p): array => $packages->apiBundles($p)))->diff(
            (string) file_get_contents($this->catalog->snapshotPath($package, $from)),
            (string) file_get_contents($this->catalog->snapshotPath($package, $to)),
            $package,
        );
        foreach ($this->enrichers as $e) {
            $e->enrich($doc);
        }
        return $doc;
    }
}
