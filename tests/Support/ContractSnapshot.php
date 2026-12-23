<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Build\RunResult;
use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\SnapshotHeader;

/** Header + contract items: the synthetic tests/fixtures/contract/surface.json. */
final class ContractSnapshot
{
    /** @return array{0: array<string, mixed>, 1: list<\CodeSurface\Snapshot\Item>} */
    public static function parts(): array
    {
        $items = ContractItems::all();
        $byExtractor = [];
        $diagnostics = [];
        foreach ($items as $i) {
            $byExtractor[$i->extractor->id][] = $i;
            $diagnostics[$i->extractor->id] ??= new Diagnostics();
        }
        $diagnostics['php-api']->increment('parse_error');
        $tree = GoldenTestCase::tree(__DIR__ . '/../fixtures/dummy/basic/package', '1.0.0');
        $source = new Obj(['commit' => str_repeat('a', 40), 'ref' => '1.0.0', 'tree' => str_repeat('b', 40), 'type' => 'git-archive']);
        $versions = array_map(static fn () => 1, $byExtractor);
        $header = SnapshotHeader::build(1, $tree, $source, new RunResult($byExtractor, $diagnostics), $versions);
        return [$header, $items];
    }
}
