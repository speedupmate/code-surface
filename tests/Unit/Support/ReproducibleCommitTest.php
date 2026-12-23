<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Support;

use CodeSurface\Support\Paths;
use CodeSurface\Support\ReproducibleCommit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** The same tree and message give the same commit id in any repo; the branch moves only on change. */
final class ReproducibleCommitTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-repro-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/w/magento/module-quote/2.4.9", 0777, true);
        file_put_contents("{$this->base}/w/magento/module-quote/2.4.9/surface.json", '{"items":[]}');
        file_put_contents("{$this->base}/w/manifest.json", '{"release":"2.4.9"}');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testReproducible(): void
    {
        $msg = 'surface/magento-2.4.9 (magento 2.4.9; generation b10)';
        $a = ReproducibleCommit::write("{$this->base}/a.git", 'surface/magento-2.4.9', "{$this->base}/w", $msg);
        touch("{$this->base}/w/manifest.json", 1234567890); // mtimes never matter
        $b = ReproducibleCommit::write("{$this->base}/b.git", 'surface/magento-2.4.9', "{$this->base}/w", $msg);
        self::assertTrue($a['changed']);
        self::assertSame($a['commit'], $b['commit'], 'same commit id in two repos, at other times');
        $object = (new Process(['git', '--git-dir=' . $this->base . '/a.git', 'cat-file', '-p', $a['commit']]))->mustRun()->getOutput();
        self::assertStringContainsString('author code-surface <code-surface@localhost> 946684800 +0000', $object);
        self::assertStringContainsString('committer code-surface <code-surface@localhost> 946684800 +0000', $object);
        self::assertStringNotContainsString('parent', $object, 'orphan');

        $again = ReproducibleCommit::write("{$this->base}/a.git", 'surface/magento-2.4.9', "{$this->base}/w", $msg);
        self::assertSame(['commit' => $a['commit'], 'changed' => false], $again, 'unchanged content: the branch stays');
        file_put_contents("{$this->base}/w/manifest.json", '{"release":"2.4.9","x":1}');
        $changed = ReproducibleCommit::write("{$this->base}/a.git", 'surface/magento-2.4.9', "{$this->base}/w", $msg);
        self::assertTrue($changed['changed']);
        self::assertNotSame($a['commit'], $changed['commit']);
    }
}
