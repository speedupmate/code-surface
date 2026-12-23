<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Toolset;

use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** bin/dev/release-source on a temporary repository laid out like the tool's. */
final class ReleaseSourceTest extends TestCase
{
    private string $base;
    private TempGitRepo $repo;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-release-test-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/app/local-packages', 0777, true);
        mkdir($this->base . '/out', 0777, true);
        $this->repo = TempGitRepo::create($this->base . '/app/local-packages')
            ->write('bin/dev/release-source', (string) file_get_contents(Paths::toolRoot() . '/bin/dev/release-source'))
            ->write('toolset/build.sh', (string) file_get_contents(Paths::toolRoot() . '/toolset/build.sh'))
            ->write('src/A.php', "<?php\n");
        chmod($this->repo->path . '/bin/dev/release-source', 0755);
        $this->repo->commitAndTag('1.0.0');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function release(string ...$args): Process
    {
        $p = new Process(['sh', $this->repo->path . '/bin/dev/release-source', ...$args], null, ['TMPDIR' => $this->base . '/out']);
        $p->run();
        return $p;
    }

    public function testWritesReproducibleSourceArchive(): void
    {
        $commit = trim($this->repo->git('rev-parse', 'HEAD'));
        $p = $this->release();
        self::assertTrue($p->isSuccessful(), $p->getErrorOutput());
        $out = trim($p->getOutput());
        self::assertStringStartsWith($this->base . '/out/code-surface-release-' . substr($commit, 0, 12) . '.', $out);
        self::assertSame(0700, fileperms($out) & 0777, 'a new folder nobody else could prepare');
        self::assertSame(trim((string) file_get_contents("$out/src.sha256")), trim($p->getErrorOutput()), 'the hash is also printed');
        self::assertSame("code-surface $commit\n", file_get_contents("$out/SOURCE"));
        self::assertSame(file_get_contents(Paths::toolRoot() . '/toolset/build.sh'), file_get_contents("$out/build.sh"));
        (new Process(['sha256sum', '-c', 'src.sha256'], $out))->mustRun();
        $list = new Process(['tar', '-tzf', "$out/src.tar.gz"]);
        $list->mustRun();
        $files = array_values(array_filter(explode("\n", $list->getOutput()), static fn (string $f): bool => $f !== '' && !str_ends_with($f, '/')));
        sort($files);
        self::assertSame(['bin/dev/release-source', 'src/A.php', 'toolset/build.sh'], $files);
        $sha = file_get_contents("$out/src.sha256");
        $again = trim($this->release($commit)->getOutput());
        self::assertNotSame($out, $again);
        self::assertSame($sha, file_get_contents("$again/src.sha256"), 'same commit, same archive');
    }

    public function testRefusesDirtyHeadAndOutputInsideTheApplication(): void
    {
        file_put_contents($this->repo->path . '/src/A.php', "<?php // changed\n");
        $p = $this->release();
        self::assertFalse($p->isSuccessful());
        self::assertStringContainsString('uncommitted changes', $p->getErrorOutput());
        $inside = new Process(['sh', $this->repo->path . '/bin/dev/release-source', 'HEAD~0'], null, ['TMPDIR' => $this->base . '/app/tmp']);
        $inside->run();
        self::assertFalse($inside->isSuccessful());
        self::assertStringContainsString('inside the application root', $inside->getErrorOutput());
    }
}
