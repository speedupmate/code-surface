<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\CloneLocator;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\SyntheticPackage;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LocalCloneSourceTest extends TestCase
{
    private string $app;
    private TempGitRepo $repo;

    protected function setUp(): void
    {
        $this->app = sys_get_temp_dir() . '/code-surface-app-' . bin2hex(random_bytes(4));
        mkdir($this->app . '/app/etc', 0777, true);
        touch($this->app . '/app/etc/env.php');
        mkdir($this->app . '/local-packages');
        $this->repo = SyntheticPackage::create($this->app . '/local-packages');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->app);
    }

    public function testLocateMaterialiseAndRelease(): void
    {
        $clone = (new CloneLocator($this->app . '/local-packages'))->locate('acme/synthetic');
        self::assertSame(realpath($this->repo->path), $clone);
        $headBefore = $this->repo->git('rev-parse', 'HEAD');
        $statusBefore = $this->repo->git('status', '--porcelain');

        $source = new LocalCloneSource($this->app);
        self::assertSame(['1.0.0', '1.1.0'], $source->tags($clone));
        foreach (['1.0.0' => '>=8.1', '1.1.0' => '>=8.2'] as $tag => $php) {
            $v = $source->materialise($clone, 'acme/synthetic', $tag);
            self::assertFalse(Paths::isInside($v->tempDir, $this->app));
            $tree = $v->tree(PackageConfig::load()->selectorFor('acme/synthetic'));
            self::assertSame($php, $tree->metadata->requires['php']);
            self::assertSame([['name' => 'Acme_Synthetic', 'path' => 'src']], $tree->metadata->modules);
            self::assertNotContains('src/Test/Unit/ThingTest.php', $tree->files);
            self::assertSame(trim($this->repo->git('rev-parse', "$tag^{commit}")), $v->commit);
            self::assertSame(['commit', 'ref', 'tree', 'type'], array_keys($v->sourceBlock()->values));
            $v->release();
            self::assertDirectoryDoesNotExist($v->tempDir);
        }
        self::assertSame($headBefore, $this->repo->git('rev-parse', 'HEAD'));
        self::assertSame($statusBefore, $this->repo->git('status', '--porcelain'));
    }

    public function testReleaseInFinallyAfterException(): void
    {
        $v = (new LocalCloneSource($this->app))->materialise($this->repo->path, 'acme/synthetic', '1.0.0');
        try {
            try {
                throw new \RuntimeException('boom');
            } finally {
                $v->release();
            }
        } catch (\RuntimeException) {
        }
        self::assertDirectoryDoesNotExist($v->tempDir);
    }

    public function testUnknownTagListsNearest(): void
    {
        $this->expectExceptionMessage('Nearest tags: 1.0.0');
        (new LocalCloneSource($this->app))->materialise($this->repo->path, 'acme/synthetic', '1.0.9');
    }

    public function testTempRootInsideApplicationIsRefused(): void
    {
        $this->expectExceptionMessage('inside the application root');
        new LocalCloneSource($this->app, $this->app . '/local-packages');
    }

    public function testNoMatchingCloneNamesCandidates(): void
    {
        $this->expectExceptionMessage('Candidates: ' . basename($this->repo->path) . ' (acme/synthetic)');
        (new CloneLocator($this->app . '/local-packages'))->locate('acme/other');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function forbidden(): iterable
    {
        yield 'checkout' => ['checkout', ['1.0.0']];
        yield 'fetch' => ['fetch', []];
        yield 'worktree' => ['worktree', ['add', '/tmp/x']];
        yield 'reset' => ['reset', ['--hard']];
        yield 'config' => ['config', ['user.name', 'x']];
        yield 'tag delete' => ['tag', ['-d', '1.0.0']];
        yield 'tag create' => ['tag', ['new']];
    }

    /** @param list<string> $args */
    #[DataProvider('forbidden')]
    public function testGuardRejectsWritingCommands(string $sub, array $args): void
    {
        $before = $this->repo->git('for-each-ref');
        try {
            (new GitReader($this->repo->path))->run($sub, ...$args);
            self::fail("git $sub was allowed");
        } catch (\LogicException $e) {
            self::assertStringContainsString('not allowed', $e->getMessage() . ' not allowed');
        }
        self::assertSame($before, $this->repo->git('for-each-ref'));
    }
}
