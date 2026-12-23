<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Build;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Cli\BuildCommand;
use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Snapshot\InvalidItem;
use CodeSurface\Snapshot\SnapshotExists;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\DummyExtractor;
use CodeSurface\Tests\Support\SyntheticPackage;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class BuildPipelineTest extends TestCase
{
    private TempGitRepo $repo;
    private string $out;
    private string $temp;

    protected function setUp(): void
    {
        $this->repo = SyntheticPackage::create();
        $this->out = sys_get_temp_dir() . '/code-surface-out-' . bin2hex(random_bytes(4));
        // a private temp root: a concurrent tool run (e.g. the MCP server) also uses the shared temp folder
        $this->temp = $this->out . '-tmp';
        mkdir($this->temp, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->repo->remove();
        Paths::removeDir($this->out);
        Paths::removeDir($this->temp);
    }

    private function pipeline(DummyExtractor ...$extractors): BuildPipeline
    {
        return new BuildPipeline(new ExtractorRegistry($extractors), new LocalCloneSource(null, $this->temp), new StoreLayout($this->out . '/store'), PackageConfig::load());
    }

    public function testTwoBuildsAreByteIdenticalAndTempIsReleased(): void
    {
        $before = $this->tempDirs();
        $a = $this->pipeline(new DummyExtractor())->build('acme/synthetic', '1.1.0', $this->repo->path, $this->out . '/a');
        $b = $this->pipeline(new DummyExtractor())->build('acme/synthetic', '1.1.0', $this->repo->path, $this->out . '/b');
        self::assertSame(hash_file('sha256', $a->paths['json']), hash_file('sha256', $b->paths['json']));
        self::assertSame(hash_file('sha256', (string) $a->paths['md']), hash_file('sha256', (string) $b->paths['md']));
        self::assertSame(5, $a->counts['di']);
        self::assertSame($before, $this->tempDirs());
        $json = (string) file_get_contents($a->paths['json']);
        self::assertStringNotContainsString($this->repo->path, $json);
        self::assertStringNotContainsString('ThingTest.php', $json);
    }

    public function testStoreTargetAndNoOverwrite(): void
    {
        $r = $this->pipeline(new DummyExtractor())->build('acme/synthetic', '1.0.0', $this->repo->path);
        self::assertSame($this->out . '/store/b' . \CodeSurface\Build\BuilderVersion::CURRENT . '/acme/synthetic/1.0.0/surface.json', $r->paths['json']);
        $hash = hash_file('sha256', $r->paths['json']);
        try {
            $this->pipeline(new DummyExtractor())->build('acme/synthetic', '1.0.0', $this->repo->path);
            self::fail('overwrite allowed');
        } catch (SnapshotExists) {
        }
        self::assertSame($hash, hash_file('sha256', $r->paths['json']));
    }

    public function testNewGenerationLeavesOldGenerationUntouched(): void
    {
        $b1 = $this->pipeline(new DummyExtractor())->build('acme/synthetic', '1.0.0', $this->repo->path);
        $hash = hash_file('sha256', $b1->paths['json']);
        $mtime = filemtime($b1->paths['json']);
        $gen2 = new BuildPipeline(new ExtractorRegistry([new DummyExtractor('dummy', [], false, 2)]), new LocalCloneSource(null, $this->temp), new StoreLayout($this->out . '/store'), PackageConfig::load(), \CodeSurface\Build\BuilderVersion::CURRENT + 1);
        $b2 = $gen2->build('acme/synthetic', '1.0.0', $this->repo->path);
        $next = \CodeSurface\Build\BuilderVersion::CURRENT + 1;
        self::assertSame($this->out . "/store/b$next/acme/synthetic/1.0.0/surface.json", $b2->paths['json']);
        self::assertSame($next, json_decode((string) file_get_contents($b2->paths['json']), true)['builder_version']);
        self::assertSame($hash, hash_file('sha256', $b1->paths['json']));
        self::assertSame($mtime, filemtime($b1->paths['json']));
    }

    public function testInvalidItemFailsWithNothingWrittenAndNoTempLeft(): void
    {
        $before = $this->tempDirs();
        try {
            $this->pipeline(new DummyExtractor('dummy', [], true))->build('acme/synthetic', '1.0.0', $this->repo->path, $this->out . '/c');
            self::fail('invalid item accepted');
        } catch (InvalidItem) {
        }
        self::assertDirectoryDoesNotExist($this->out . '/c');
        self::assertSame($before, $this->tempDirs());
    }

    public function testOnlyRequiresOut(): void
    {
        $tester = new CommandTester(new BuildCommand(new ExtractorRegistry([new DummyExtractor()])));
        $this->expectExceptionMessage('pass --out');
        $tester->execute(['package' => 'acme/synthetic', 'version' => '1.0.0', '--clone' => $this->repo->path, '--only' => 'dummy']);
    }

    public function testCommandBuildsWithOnlyAndOut(): void
    {
        $tester = new CommandTester(new BuildCommand(new ExtractorRegistry([new DummyExtractor(), new DummyExtractor('other', ['dummy'])])));
        $tester->execute(['package' => 'acme/synthetic', 'version' => '1.0.0', '--clone' => $this->repo->path, '--only' => 'other', '--out' => $this->out . '/d']);
        self::assertSame(0, $tester->getStatusCode());
        $json = json_decode((string) file_get_contents($this->out . '/d/surface.json'), true);
        self::assertSame(['dummy' => 1, 'other' => 1], $json['extractors']);
        self::assertStringContainsString('surface.md', $tester->getDisplay());
    }

    /** @return list<string> */
    private function tempDirs(): array
    {
        return array_values(array_diff(scandir($this->temp) ?: [], ['.', '..']));
    }
}
