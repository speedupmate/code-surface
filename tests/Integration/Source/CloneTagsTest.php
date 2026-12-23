<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Cli\DoctorCommand;
use CodeSurface\Source\CloneTagFetcher;
use CodeSurface\Source\GitReader;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Stale clones: doctor/clones list show newer remote tags (ls-remote only); `clones fetch-tags` adds tags and nothing else. */
final class CloneTagsTest extends TestCase
{
    private string $base;
    private TempGitRepo $origin;
    private string $clone;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-clonetags-' . bin2hex(random_bytes(4));
        mkdir($this->base, 0777, true);
        $this->origin = TempGitRepo::create($this->base)->write('composer.json', '{"name": "acme/pkg"}')->commitAndTag('1.0.0');
        $this->origin->write('a.txt', "a\n")->commitAndTag('1.1.0');
        $this->clone = $this->base . '/clone';
        (new Process(['git', 'clone', '--quiet', $this->origin->path, $this->clone]))->mustRun();
        // after the clone: a patch on the older line (the newest tag stays 1.1.0) and a pre-release
        $this->origin->write('b.txt', "b\n")->commitAndTag('1.0.1');
        $this->origin->write('c.txt', "c\n")->commitAndTag('1.2.0-beta');
        mkdir($this->base . '/data', 0777, true);
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function git(string ...$args): string
    {
        $p = new Process(['git', '-C', $this->clone, ...$args]);
        $p->mustRun();
        return trim($p->getOutput());
    }

    public function testStatusComparesEveryStableTagWithoutFetching(): void
    {
        $s = DoctorCommand::cloneStatus($this->clone, true, $this->base . '/data');
        self::assertSame('1.1.0', $s['newest'], 'the newest tag is current, yet a line is behind');
        self::assertSame(['1.0.1'], $s['missing'], 'pre-releases ignored');
        self::assertSame(['1.0' => ['local' => '1.0.0', 'remote' => '1.0.1']], $s['lines']);
        self::assertStringContainsString('lacks 1 stable remote tag (lines behind: 1.0: 1.0.0 < 1.0.1)', $s['detail']);
        self::assertSame("1.0.0\n1.1.0", $this->git('tag', '--list'), 'ls-remote fetched nothing');
        self::assertNull(DoctorCommand::cloneStatus($this->clone, false)['missing'], 'offline: remote not asked');

        $cached = \CodeSurface\Source\CloneTags::cached($this->base . '/data', $this->clone);
        self::assertSame(['1.0.0', '1.0.1', '1.1.0'], $cached['tags'], 'the remote answer is kept for check reports');
        $info = \CodeSurface\Source\CloneTags::sourceInfo('clone', ['1.0.0', '1.1.0', '1.2.0-beta'], $cached['tags'], $cached['checked_at'], '1.0.0', '1.1.0');
        self::assertSame('1.1.0', $info['newest_tag']);
        self::assertSame(['1.0' => ['local' => '1.0.0', 'remote' => '1.0.1'], '1.1' => ['local' => '1.1.0', 'remote' => '1.1.0']], $info['lines'], 'per line of the range ends');
        self::assertTrue($info['behind_remote']);
        self::assertNull(\CodeSurface\Source\CloneTags::sourceInfo('clone', ['1.0.0'], null, null, '1.0.0', '1.0.0')['behind_remote'], 'unknown without a remote answer');
    }

    public function testFetchTagsAddsTagsAndMovesNothingElse(): void
    {
        $head = $this->git('rev-parse', 'HEAD');
        $remoteMain = $this->git('rev-parse', 'refs/remotes/origin/main');
        $r = (new CloneTagFetcher())->fetch($this->clone);
        self::assertSame(['1.0.1', '1.2.0-beta'], $r['new']);
        self::assertSame('1.1.0', $r['newest']);
        self::assertSame([], DoctorCommand::cloneStatus($this->clone, true, $this->base . '/data')['missing'], 'nothing missing after the fetch');
        self::assertSame($head, $this->git('rev-parse', 'HEAD'), 'no checkout');
        self::assertSame($remoteMain, $this->git('rev-parse', 'refs/remotes/origin/main'), 'remote-tracking branch not advanced');
        self::assertFileDoesNotExist($this->clone . '/.git/FETCH_HEAD');
        self::assertSame('', $this->git('status', '--porcelain'));
        self::assertSame([], (new CloneTagFetcher())->fetch($this->clone)['new'], 'second run: nothing new');
    }

    public function testGitReaderAllowsOnlyConfigGet(): void
    {
        $this->expectException(\LogicException::class);
        (new GitReader($this->clone))->run('config', 'user.name', 'x');
    }

    /** Doctor flags a shallow clone (history cut, tags often incomplete). */
    public function testShallowCloneIsFlagged(): void
    {
        $shallow = $this->base . '/shallow';
        (new \Symfony\Component\Process\Process(['git', 'clone', '--quiet', '--depth', '1', 'file://' . $this->clone, $shallow]))->mustRun();
        $s = DoctorCommand::cloneStatus($shallow, false);
        self::assertTrue($s['shallow']);
        self::assertStringContainsString('shallow clone: tags and whole lines may be missing', $s['detail']);
        self::assertFalse(DoctorCommand::cloneStatus($this->clone, false)['shallow']);
    }

    /** A shallow clone that has every stable tag of its remote is fine: no warning text. */
    public function testShallowCloneWithEveryTagIsNotAWarning(): void
    {
        $shallow = $this->base . '/shallow2';
        (new \Symfony\Component\Process\Process(['git', 'clone', '--quiet', '--depth', '1', 'file://' . $this->clone, $shallow]))->mustRun();
        (new \Symfony\Component\Process\Process(['git', '-C', $shallow, 'fetch', '--quiet', '--tags']))->mustRun();
        $s = DoctorCommand::cloneStatus($shallow, true, $this->base . '/data');
        self::assertTrue($s['shallow']);
        self::assertSame([], $s['missing']);
        self::assertStringContainsString('shallow clone (history cut), but it has every stable tag of its remote', $s['detail']);
        self::assertStringNotContainsString('may be missing', $s['detail']);
    }
}
