<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Security;

use CodeSurface\Docs\NotesRepository;
use CodeSurface\Source\CloneTagFetcher;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Support\Paths;
use CodeSurface\Support\ReproducibleCommit;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** A clone somebody else can write to: commands named in its config and its hooks never run. Each one here would create a file. */
final class ForeignCloneTest extends TestCase
{
    private string $base;
    private string $ran;
    private TempGitRepo $origin;
    private string $clone;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-foreign-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        $this->ran = $this->base . '/ran';
        $this->origin = TempGitRepo::create($this->base)->write('composer.json', '{"name": "acme/pkg"}')->write('a.txt', "a\n")
            ->write('.gitattributes', "*.txt filter=x\n")->commitAndTag('1.0.0');
        $this->clone = $this->base . '/clone';
        (new Process(['git', 'clone', '--quiet', $this->origin->path, $this->clone]))->mustRun();
        $this->origin->write('b.txt', "b\n")->commitAndTag('1.1.0');
        $this->config('filter.x.smudge', "touch {$this->ran}; cat");
        $this->config('filter.x.clean', "touch {$this->ran}; cat");
        $this->config('core.fsmonitor', "touch {$this->ran}; false");
        $this->hooks($this->clone . '/.git');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function config(string $key, string $value): void
    {
        (new Process(['git', 'config', '--file', $this->clone . '/.git/config', $key, $value]))->mustRun();
    }

    private function hooks(string $gitDir): void
    {
        foreach (['reference-transaction', 'post-merge', 'post-checkout', 'post-index-change'] as $hook) {
            if (!is_dir("$gitDir/hooks")) {
                mkdir("$gitDir/hooks");
            }
            file_put_contents("$gitDir/hooks/$hook", "#!/bin/sh\ntouch {$this->ran}\n");
            chmod("$gitDir/hooks/$hook", 0755);
        }
    }

    public function testTheseCommandsDoRunWithPlainGit(): void
    {
        (new Process(['git', '-C', $this->clone, 'archive', '--format=tar', '-o', $this->base . '/x.tar', '1.0.0']))->mustRun();
        self::assertFileExists($this->ran, 'precondition: the filter');
        unlink($this->ran);
        (new Process(['git', '-C', $this->clone, 'fetch', '--quiet', 'origin', 'refs/tags/*:refs/tags/*']))->mustRun();
        self::assertFileExists($this->ran, 'precondition: the hook');
    }

    public function testUnpackingAVersion(): void
    {
        $v = (new LocalCloneSource(null))->materialise($this->clone, 'acme/pkg', '1.0.0');
        self::assertSame("a\n", file_get_contents($v->root . '/a.txt'));
        $v->release();
        self::assertFileDoesNotExist($this->ran);
    }

    public function testTagsOfTheRemoteAndFetchingThem(): void
    {
        self::assertSame(['1.0.0', '1.1.0'], (new GitReader($this->clone))->remoteTags());
        self::assertSame(['1.1.0'], (new CloneTagFetcher())->fetch($this->clone)['new']);
        self::assertFileDoesNotExist($this->ran);
    }

    public function testARemoteThatIsACommand(): void
    {
        $this->config('protocol.ext.allow', 'always');
        $this->config('remote.origin.url', "ext::sh -c touch% {$this->ran}");
        self::assertNull((new GitReader($this->clone))->remoteTags());
        try {
            (new CloneTagFetcher())->fetch($this->clone);
            self::fail('fetched from a command');
        } catch (\RuntimeException) {
        }
        $this->config('remote.origin.url', "--upload-pack=touch {$this->ran}");
        self::assertNull((new GitReader($this->clone))->remoteTags());
        self::assertFileDoesNotExist($this->ran);
    }

    public function testPullingTheNotes(): void
    {
        self::assertSame('pulled', (new NotesRepository($this->clone, $this->origin->path))->sync()['action']);
        self::assertSame("b\n", file_get_contents($this->clone . '/b.txt'));
        self::assertSame('up-to-date', (new NotesRepository($this->clone, $this->origin->path))->sync()['action']);
        self::assertFileDoesNotExist($this->ran);
        foreach (['core.fsmonitor', 'filter.x.clean', 'filter.x.smudge'] as $key) {
            (new Process(['git', 'config', '--file', $this->clone . '/.git/config', '--unset', $key]))->mustRun();
        }
        $status = new Process(['git', '-C', $this->clone, 'status', '--porcelain', '--branch']);
        self::assertSame("## main...origin/main\n", $status->mustRun()->getOutput(), 'the clone is left as a pull leaves it');
    }

    public function testWritingABranchOfASharedRepo(): void
    {
        $bare = $this->base . '/bare.git';
        (new Process(['git', 'init', '--quiet', '--bare', $bare]))->mustRun();
        $this->hooks($bare);
        mkdir($this->base . '/w');
        file_put_contents($this->base . '/w/x', "x\n");
        self::assertTrue(ReproducibleCommit::write($bare, 'surface/x', $this->base . '/w', 'x')['changed']);
        self::assertFalse(ReproducibleCommit::write($bare, 'surface/x', $this->base . '/w', 'x')['changed']);
        self::assertFileDoesNotExist($this->ran);
    }

    public function testRefsThatLeadElsewhereAreNotWritten(): void
    {
        $out = $this->base . '/elsewhere';
        rename($this->clone . '/.git/refs/tags', $out);
        symlink($out, $this->clone . '/.git/refs/tags');
        $before = scandir($out);
        try {
            (new CloneTagFetcher())->fetch($this->clone);
            self::fail('wrote through a link');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('refs/tags is a link', $e->getMessage());
        }
        self::assertSame($before, scandir($out));
        self::assertStringContainsString('1.0.0', (new GitReader($this->clone))->run('tag', '--list'), 'reading is fine');
    }

    public function testAWorktreeAndABranchSwitchAreSeen(): void
    {
        $tree = $this->base . '/tree';
        $this->origin->git('worktree', 'add', '-q', '-b', 'other', $tree, '1.0.0');
        self::assertSame($this->origin->git('rev-parse', '1.0.0'), (new GitReader($tree))->run('rev-parse', 'HEAD'));
        $git = new GitReader($this->origin->path);
        self::assertSame($this->origin->git('rev-parse', '1.1.0'), $git->run('rev-parse', 'HEAD'));
        $this->origin->git('checkout', '-q', '--detach', '1.0.0');
        self::assertSame($this->origin->git('rev-parse', '1.0.0'), $git->run('rev-parse', 'HEAD'));
    }
}
