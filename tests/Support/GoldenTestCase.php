<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Build\ExtractorRunner;
use CodeSurface\Build\RunResult;
use CodeSurface\Extractor\Extractor;
use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Package\FileSelector;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\PackageMetadataReader;
use CodeSurface\Package\PackageTree;
use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Item;
use PHPUnit\Framework\TestCase;

/**
 * Runs an extractor (plus its dependencies) over tests/fixtures/<kind>/<case>/package and compares
 * the canonical JSON of its items and diagnostics with tests/fixtures/<kind>/<case>/expected.json.
 * UPDATE_GOLDEN=1 rewrites the expected files; review the diff before committing.
 */
abstract class GoldenTestCase extends TestCase
{
    protected const FIXTURES = __DIR__ . '/../fixtures';

    /** @param list<Extractor> $dependencies */
    protected function assertGolden(Extractor $extractor, string $case, array $dependencies = [], string $version = '1.0.0'): RunResult
    {
        $dir = static::FIXTURES . '/' . $case;
        $result = $this->runOn($dir . '/package', [$extractor, ...$dependencies], $extractor->id(), $version);
        $actual = CanonicalJson::encode([
            'diagnostics' => $result->diagnostics[$extractor->id()]->toObj(),
            'items' => array_map(static fn (Item $i): array => $i->toArray(), $result->itemsByExtractor[$extractor->id()]),
        ]);
        $expectedFile = $dir . '/expected.json';
        if (getenv('UPDATE_GOLDEN') === '1' || !is_file($expectedFile)) {
            file_put_contents($expectedFile, $actual);
            if (getenv('UPDATE_GOLDEN') !== '1') {
                self::fail("Golden file $expectedFile did not exist and was written; review it and rerun.");
            }
        }
        self::assertSame(file_get_contents($expectedFile), $actual, "Golden mismatch for $case (UPDATE_GOLDEN=1 to rewrite)");
        return $result;
    }

    /** @param list<Extractor> $extractors */
    protected function runOn(string $packageDir, array $extractors, string $target, string $version = '1.0.0'): RunResult
    {
        $tree = self::tree($packageDir, $version);
        $ordered = (new ExtractorRegistry($extractors))->ordered([$target]);
        return (new ExtractorRunner())->run($tree, $ordered);
    }

    public static function tree(string $packageDir, string $version = '1.0.0', ?FileSelector $selector = null): PackageTree
    {
        return PackageTree::fromDirectory(
            $packageDir,
            $selector ?? PackageConfig::load()->selectorFor(''),
            static fn (string $root, array $files) => (new PackageMetadataReader())->read($root, $files, $version),
        );
    }

    /** @return array<string, Item> items of one extractor keyed by key */
    protected static function byKey(RunResult $result, string $extractorId): array
    {
        $out = [];
        foreach ($result->itemsByExtractor[$extractorId] as $item) {
            $out[$item->key] = $item;
        }
        return $out;
    }
}
