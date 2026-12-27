<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Core\CorePackages;
use CodeSurface\Core\CoreRepoSource;
use CodeSurface\Core\CoreSource;
use CodeSurface\Core\CoreSources;
use CodeSurface\Core\Distributions;
use CodeSurface\Pack\CheckedExtension;
use CodeSurface\Pack\Packs;

/** The findings about the extension itself, per range of a check: its composer.json, and what the rule packs find. */
final class ExtensionFindings
{
    /** @param \Closure(): CoreSource $core */
    public function __construct(private readonly \Closure $core)
    {
    }

    /** @return array<int, list<ExtensionFinding>> number of the range in the run => findings */
    public function of(CheckRun $run): array
    {
        $out = [];
        $constraints = new ConstraintCheck($run->composer, (string) @file_get_contents("{$run->folder}/composer.json"));
        $plugins = [];
        foreach ($run->raws as $raw) {
            if ($raw->how === 'plugin' && ($raw->extra['plugin'] ?? '') !== '') {
                $plugins[] = ['target' => $raw->target, 'plugin' => (string) $raw->extra['plugin']];
            }
        }
        $has = $this->items($run);
        $core = [];
        $seen = [];
        foreach ($run->runs as $n => [$range]) {
            if (CorePackages::isCore($range->package)) {
                $core[$n] = $range;
                continue;
            }
            $from = self::requires($run, $range->package, $range->from);
            $to = self::requires($run, $range->package, $range->to);
            $out[$n] = $constraints->package($range->package, $range->to, "{$range->package} {$range->to}", $to);
            $checked = new CheckedExtension($run->ctx ?? throw new \LogicException('usages not extracted'), $range->package, $range->from, $range->to, $from, $to, $run->packages(), $plugins, $has);
            foreach (Packs::active() as $pack) {
                foreach ($pack->extensionFindings($checked) as $finding) {
                    if (!isset($seen[$finding->id()])) {
                        $seen[$finding->id()] = true;
                        foreach (Packs::active() as $judge) {
                            $finding->coverage ??= $judge->extensionFindingCoverage($finding, $checked);
                        }
                        $out[$n][] = $finding;
                    }
                }
            }
        }
        foreach ($this->core($constraints, $core, $run) as $n => $findings) {
            $out[$n] = $findings;
        }
        return array_filter($out);
    }

    /**
     * Magento packages and PHP against the release the core check goes to. A package's finding is in its own report when it
     * has one, else in the first core report.
     *
     * @param array<int, Range> $ranges
     * @return array<int, list<ExtensionFinding>>
     */
    private function core(ConstraintCheck $constraints, array $ranges, CheckRun $run): array
    {
        if ($ranges === []) {
            return [];
        }
        $first = array_key_first($ranges);
        $release = $ranges[$first]->to;
        $distribution = Distributions::of($release);
        $label = $distribution === null ? "Magento $release" : $distribution->label() . ' ' . substr($release, strlen($distribution->id()) + 1);
        $source = ($this->core)();
        $repo = $source instanceof CoreSources ? $source->repo() : ($source instanceof CoreRepoSource ? $source : null);
        $repo = $repo !== null && $repo->available() && $repo->has($release) ? $repo : null;
        $out = [];
        foreach (array_keys($constraints->requires()) as $package) {
            if (!str_starts_with($package, 'magento/')) {
                continue;
            }
            $entry = $repo?->lockEntry($release, $package);
            $version = match (true) {
                $entry !== null => $entry['name'] === $package ? $entry['version'] : ($entry['replace'][$package] ?? null),
                $distribution === null && $repo === null => $source->versions()->packageVersion($release, $package),
                default => null, // not part of the release, or its version is not known here
            };
            if ($version === null || preg_match('~^v?\d~', (string) $version) !== 1) {
                continue;
            }
            $n = $first;
            foreach ($ranges as $k => $range) {
                if (CorePackages::composerName($range->package) === $package) {
                    $n = $k;
                    break;
                }
            }
            $out[$n] = [...$out[$n] ?? [], ...$constraints->allows($package, (string) $version, $label)];
        }
        $php = $repo?->lockEntry($release, CorePackages::FRAMEWORK)['require']['php'] ?? null;
        foreach ($php === null ? $ranges : [] as $range) {
            $php ??= self::requires($run, $range->package, $release)['php'] ?? null;
        }
        $out[$first] = [...$out[$first] ?? [], ...$constraints->php($php === null ? null : (string) $php, $label),
            ...($run->ctx === null ? [] : NullableParameters::find($run->ctx, $php === null ? null : (string) $php, $label)),
            ...($run->ctx === null || $repo === null || !$repo->has($ranges[$first]->from) ? [] : LostLibraries::find($run->ctx, $repo->namespaces($ranges[$first]->from), $repo->namespaces($release), $constraints->requires(), $label))];
        return $out;
    }

    /** @return array<string, string> */
    private static function requires(CheckRun $run, string $package, string $version): array
    {
        return array_map(strval(...), (array) (json_decode((string) file_get_contents($run->catalog->snapshotPath($package, $version)), true)['package']['requires'] ?? []));
    }

    /** @return \Closure(string $kind, string $key): bool whether a package of the check, Magento core aside, has the item; read on first use */
    private function items(CheckRun $run): \Closure
    {
        $items = null;
        return static function (string $kind, string $key) use (&$items, $run): bool {
            if ($items === null) {
                $items = [];
                foreach ($run->runs as [$range]) {
                    foreach (CorePackages::isCore($range->package) ? [] : [$range->from, $range->to] as $version) {
                        foreach (json_decode((string) file_get_contents($run->catalog->snapshotPath($range->package, $version)), true)['items'] as $i) {
                            $items["{$i['kind']}|{$i['key']}"] = true;
                        }
                    }
                }
            }
            return isset($items["$kind|$key"]);
        };
    }
}
