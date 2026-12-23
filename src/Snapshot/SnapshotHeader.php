<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

use CodeSurface\Build\RunResult;
use CodeSurface\Package\PackageTree;

/**
 * The header of a snapshot. No timestamps, hosts, users or absolute paths.
 */
final class SnapshotHeader
{
    public const FORMAT_VERSION = 1;

    /**
     * @param array<string, int> $extractorVersions id => version of the extractors that ran
     * @return array<string, mixed> header fields (without items)
     */
    public static function build(int $builderVersion, PackageTree $tree, Obj $source, RunResult $result, array $extractorVersions): array
    {
        $counts = array_fill_keys(Kind::ids(), 0);
        foreach ($result->allItems() as $item) {
            $counts[$item->kind->value]++;
        }
        $diagnostics = [];
        foreach ($result->diagnostics as $id => $d) {
            $diagnostics[$id] = $d->toObj();
        }
        ksort($extractorVersions, SORT_STRING);
        return [
            'builder_version' => $builderVersion,
            'counts' => new Obj($counts),
            'diagnostics' => new Obj($diagnostics),
            'extractors' => new Obj($extractorVersions),
            'format_version' => self::FORMAT_VERSION,
            'package' => $tree->metadata->toObj(),
            'selection' => $tree->selection(),
            'source' => $source,
        ];
    }
}
