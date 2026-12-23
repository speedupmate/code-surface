<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Docs;

use CodeSurface\Docs\NotesRepository;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;

/** `notes sync`: clone, fast-forward, refuse a foreign origin or a path inside a clone folder. */
final class NotesRepositoryTest extends TestCase
{
    private string $base;
    private TempGitRepo $origin;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-notes-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        $this->origin = TempGitRepo::create($this->base)->write('docs/a.md', "# A\n")->commitAndTag('v1');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testCloneThenPull(): void
    {
        $notes = new NotesRepository($this->base . '/data/hyva-docs', $this->origin->path);
        self::assertSame('missing', $notes->status()['state']);
        $first = $notes->sync();
        self::assertSame('cloned', $first['action']);
        self::assertFileExists($this->base . '/data/hyva-docs/docs/a.md');
        self::assertSame('up-to-date', $notes->sync()['action']);
        $this->origin->write('docs/b.md', "# B\n")->commitAndTag('v2');
        $pulled = $notes->sync();
        self::assertSame('pulled', $pulled['action']);
        self::assertNotSame($first['commit'], $pulled['commit']);
        self::assertSame(['present', $pulled['commit'], $this->origin->path], [$notes->status()['state'], $notes->status()['commit'], $notes->status()['origin']]);
    }

    /** Without a configured address: an existing clone is pulled from its own origin, a first clone is refused with what to set. */
    public function testWithoutAnAddress(): void
    {
        self::assertNull(\CodeSurface\Runtime\RuntimeConfig::resolve([], [], '/', $this->base . '/tool')->notesUrl, 'no built-in address');
        $path = $this->base . '/data/hyva-docs';
        (new NotesRepository($path, $this->origin->path))->sync();
        $this->origin->write('docs/b.md', "# B\n")->commitAndTag('v2');
        self::assertSame('pulled', (new NotesRepository($path, null))->sync()['action']);
        self::assertFileExists("$path/docs/b.md");
        $this->expectExceptionMessage('set notes_url in the config file');
        (new NotesRepository($this->base . '/other/hyva-docs', null))->sync();
    }

    public function testRefusesForeignOriginAndForbiddenPaths(): void
    {
        $other = TempGitRepo::create($this->base)->write('x', "x\n")->commitAndTag('1');
        try {
            (new NotesRepository($other->path, $this->origin->path))->sync();
            self::fail('a clone of another origin must not be pulled');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('refusing to pull', $e->getMessage());
        }
        mkdir($this->base . '/clones/tool', 0777, true);
        $own = new NotesRepository($this->base . '/clones/tool/.knowledge/hyva-docs', $this->origin->path, [$this->base . '/clones'], null, $this->base . '/clones/tool');
        self::assertSame('cloned', $own->sync()['action'], 'the tool\'s own checkout in a clone folder may hold its notes');
        $this->expectExceptionMessage('refusing to write there');
        (new NotesRepository($this->base . '/clones/hyva-docs', $this->origin->path, [$this->base . '/clones']))->sync();
    }
}
