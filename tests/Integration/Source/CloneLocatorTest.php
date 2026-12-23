<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Source\CloneLocator;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;

/** Clones in several folders and per-package clone paths. */
final class CloneLocatorTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-locator-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/a', 0777, true);
        mkdir($this->base . '/b', 0777, true);
        mkdir($this->base . '/elsewhere', 0777, true);
        TempGitRepo::create($this->base . '/a')->write('composer.json', '{"name": "acme/one"}')->commitAndTag('1.0.0');
        TempGitRepo::create($this->base . '/b')->write('composer.json', '{"name": "acme/two"}')->commitAndTag('1.0.0');
        TempGitRepo::create($this->base . '/elsewhere')->write('composer.json', '{"name": "acme/two"}')->commitAndTag('2.0.0');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testSeveralFoldersAndClonePaths(): void
    {
        $locator = new CloneLocator([$this->base . '/a', $this->base . '/b', $this->base . '/missing']);
        self::assertStringStartsWith(realpath($this->base . '/a') . '/', $locator->locate('acme/one'));
        self::assertStringStartsWith(realpath($this->base . '/b') . '/', $locator->locate('acme/two'));

        $other = (string) glob($this->base . '/elsewhere/*')[0];
        $pinned = new CloneLocator([$this->base . '/a', $this->base . '/b'], null, ['acme/two' => $other]);
        self::assertSame(realpath($other), $pinned->locate('acme/two'), 'clone_paths wins over folder scanning');

        $twice = new CloneLocator([$this->base . '/b', $this->base . '/elsewhere']);
        try {
            $twice->locate('acme/two');
            self::fail('two clones of one package must be ambiguous');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('2 clones provide acme/two', $e->getMessage());
            self::assertStringContainsString('clone_paths', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        (new CloneLocator([$this->base . '/a'], null, ['acme/one' => $this->base . '/missing']))->locate('acme/one');
    }
}
