<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Diff;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Build\BuildPipeline;
use CodeSurface\Cli\DiffCommand;
use CodeSurface\Diff\DiffExists;
use CodeSurface\Diff\DiffMarkdownRenderer;
use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\DiffContract;
use CodeSurface\Tests\Support\SyntheticPackage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class DiffCommandTest extends TestCase
{
    private string $out;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/code-surface-diff-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->out);
    }

    public function testContractMarkdownGolden(): void
    {
        $md = (new DiffMarkdownRenderer())->render(json_decode(DiffContract::document()->encode(), false));
        $file = __DIR__ . '/../../fixtures/diff-contract/diff.md';
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents($file, $md);
        }
        self::assertSame(file_get_contents($file), $md);
    }

    public function testDiffCommandWritesStoreAndRefusesOverwrite(): void
    {
        $repo = SyntheticPackage::create();
        try {
            $pipeline = new BuildPipeline(new ExtractorRegistry([new PhpApiExtractor()]), new LocalCloneSource(null), new StoreLayout($this->out . '/store'), PackageConfig::load());
            $pipeline->build('acme/synthetic', '1.0.0', $repo->path);
            $pipeline->build('acme/synthetic', '1.1.0', $repo->path);
            $run = fn (array $extra = []) => (new CommandTester(new DiffCommand()))->execute(['package' => 'acme/synthetic', 'from' => '1.0.0', 'to' => '1.1.0', '--store' => $this->out . '/store'] + $extra);
            self::assertSame(0, $run());
            $dir = $this->out . '/store/b' . BuilderVersion::CURRENT . '/acme/synthetic/diffs/1.0.0..1.1.0';
            $json = json_decode((string) file_get_contents("$dir/diff.json"), true);
            self::assertSame('method:Acme\\Synthetic\\Model\\Thing::run', $json['items'][0]['key']);
            self::assertSame('breaking', $json['items'][0]['severity']);
            self::assertSame(['php-api.method.param-added-optional'], $json['items'][0]['rules']);
            self::assertFileExists("$dir/diff.md");
            self::assertSame(0, $run(['--out' => $this->out . '/copy']));
            self::assertFileEquals("$dir/diff.json", $this->out . '/copy/diff.json');
            $this->expectException(DiffExists::class);
            $run();
        } finally {
            $repo->remove();
        }
    }
}
