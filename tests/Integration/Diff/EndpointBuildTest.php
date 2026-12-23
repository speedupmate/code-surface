<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Diff;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Diff\DiffService;
use CodeSurface\Diff\PipelineEndpointBuilder;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\ClonePathSource;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\SyntheticPackage;
use PHPUnit\Framework\TestCase;

final class EndpointBuildTest extends TestCase
{
    public function testDiffBuildsMissingEndpointsOnce(): void
    {
        $repo = SyntheticPackage::create();
        $repo->write('src/Model/Thing.php', "<?php\nnamespace Acme\\Synthetic\\Model;\n\nclass Thing\n{\n    public function run(?callable \$callback = null, int \$times = 1): void\n    {\n    }\n}\n")->commitAndTag('1.2.0');
        $store = sys_get_temp_dir() . '/code-surface-ep-' . bin2hex(random_bytes(4));
        // a private temp root: a concurrent tool run (e.g. the MCP server) also uses the shared temp folder
        $tempRoot = $store . '-tmp';
        mkdir($tempRoot, 0777, true);
        $headBefore = $repo->git('rev-parse', 'HEAD');
        try {
            $catalog = new StoreCatalog(new StoreLayout($store), 2);
            $pipeline = new BuildPipeline(new ExtractorRegistry([new PhpApiExtractor()]), new LocalCloneSource(null, $tempRoot), new StoreLayout($store), PackageConfig::load(), 2);
            $builder = new PipelineEndpointBuilder($pipeline, static fn () => new ClonePathSource(new LocalCloneSource(null, $tempRoot), $repo->path));
            $service = new DiffService($catalog, RuleBook::default(), $builder);
            $service->diff('acme/synthetic', '1.0.0', '1.1.0');
            $service->diff('acme/synthetic', '1.1.0', '1.2.0');
            self::assertSame(['acme/synthetic 1.0.0', 'acme/synthetic 1.1.0', 'acme/synthetic 1.2.0'], $builder->built);
            self::assertSame(['1.0.0', '1.1.0', '1.2.0'], $catalog->versions('acme/synthetic'));
            self::assertFileExists("$store/b2/acme/synthetic/1.2.0/surface.md");
            self::assertFileExists("$store/b2/acme/synthetic/diffs/1.1.0..1.2.0/diff.json");
            self::assertSame($headBefore, $repo->git('rev-parse', 'HEAD'));
            self::assertSame([], array_values(array_diff(scandir($tempRoot) ?: [], ['.', '..'])), 'no temp folder left');
        } finally {
            Paths::removeDir($store);
            Paths::removeDir($tempRoot);
            $repo->remove();
        }
    }
}
