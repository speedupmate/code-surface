<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Source\ReleaseHistory;
use CodeSurface\Support\Paths;
use CodeSurface\Support\ReproducibleCommit;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** Branches of a sources repo become one history per package; their content stays. */
final class ReleaseHistoryTest extends TestCase
{
    private const FILES = [
        'acme-1.0.0' => ['a.php' => 'one'],
        'acme-1.1.0' => ['a.php' => 'one', 'b.php' => 'new'],
        'acme-1.1.1' => ['a.php' => 'fixed', 'b.php' => 'new'],
        'acme-2.0.0' => ['a.php' => 'two', 'b.php' => 'new'],
        'acme-addon-1.0.0' => ['c.php' => 'other package'],
        'core-2.4.7' => ['a.php' => 'one'],
        'core-2.4.7-p1' => ['a.php' => 'backport'],
        'core-2.4.8' => ['a.php' => 'one'],
    ];

    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-history-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testJoin(): void
    {
        $repo = $this->repo('a');
        $trees = $this->git($repo, 'for-each-ref', '--format=%(refname) %(tree)');
        self::assertSame(['acme', 'acme-addon', 'core'], ReleaseHistory::prefixes($repo));

        $dates = ['1.0.0' => 1000000000, '1.1.0' => 1100000000, '2.0.0' => 1200000000, '1.1.1' => 1300000000, '9.9.9' => 1];
        self::assertSame(['releases' => 4, 'changed' => 4, 'dated' => 4], ReleaseHistory::join($repo, 'acme', $dates));
        ReleaseHistory::join($repo, 'acme-addon');
        ReleaseHistory::join($repo, 'core');

        self::assertSame($trees, $this->git($repo, 'for-each-ref', '--format=%(refname) %(tree)'), 'content unchanged');
        self::assertSame("acme-2.0.0\nacme-1.1.0\nacme-1.0.0", $this->git($repo, 'log', '--format=%s', 'acme-2.0.0'), 'without the younger 1.1.1');
        self::assertSame("acme-1.1.1\nacme-1.1.0\nacme-1.0.0", $this->git($repo, 'log', '--format=%s', 'acme-1.1.1'));
        self::assertSame('acme-1.1.0', $this->git($repo, 'log', '--format=%s', '--diff-filter=A', 'acme-2.0.0', '--', 'b.php'));
        self::assertSame('1200000000', $this->git($repo, 'log', '-1', '--format=%at', 'acme-2.0.0'));
        self::assertSame("core-2.4.8\ncore-2.4.7", $this->git($repo, 'log', '--topo-order', '--format=%s', 'core-2.4.8'));
        self::assertSame("core-2.4.7-p1\ncore-2.4.7", $this->git($repo, 'log', '--topo-order', '--format=%s', 'core-2.4.7-p1'));
        self::assertSame('acme-addon-1.0.0', $this->git($repo, 'log', '--format=%s', 'acme-addon-1.0.0'));
    }

    public function testReproducibleAndDatesAreKept(): void
    {
        [$a, $b] = [$this->repo('a'), $this->repo('b')];
        $dates = ['1.0.0' => 1000000000, '1.1.0' => 1100000000, '2.0.0' => 1200000000, '1.1.1' => 1300000000];
        ReleaseHistory::join($a, 'acme', $dates);
        ReleaseHistory::join($b, 'acme'); // joined first without dates, as an older collection
        ReleaseHistory::join($b, 'acme', $dates);
        $refs = $this->git($a, 'for-each-ref', 'refs/heads/acme-*');
        self::assertSame($refs, $this->git($b, 'for-each-ref', 'refs/heads/acme-*'), 'same commit ids in both');
        self::assertSame(['releases' => 4, 'changed' => 0, 'dated' => 4], ReleaseHistory::join($a, 'acme'), 'a second run without dates changes nothing');
        self::assertSame($refs, $this->git($a, 'for-each-ref', 'refs/heads/acme-*'));
    }

    public function testDatesOfOtherAuthorsAreNotReleaseDates(): void
    {
        $repo = $this->repo('a');
        $tree = $this->git($repo, 'rev-parse', 'core-2.4.8^{tree}');
        $commit = $this->git($repo, '-c', 'user.name=someone', '-c', 'user.email=s@example.invalid', 'commit-tree', $tree, '-m', 'core-2.4.8');
        $this->git($repo, 'update-ref', 'refs/heads/core-2.4.8', $commit);
        self::assertSame(0, ReleaseHistory::join($repo, 'core')['dated']);
        self::assertSame((string) strtotime(ReproducibleCommit::DATE), $this->git($repo, 'log', '-1', '--format=%at', 'core-2.4.8'));
    }

    private function repo(string $name): string
    {
        $repo = "{$this->base}/$name.git";
        foreach (self::FILES as $branch => $files) {
            $w = "{$this->base}/w";
            Paths::removeDir($w);
            mkdir($w, 0777, true);
            foreach ($files as $file => $content) {
                file_put_contents("$w/$file", $content);
            }
            ReproducibleCommit::write($repo, $branch, $w, $branch);
        }
        return $repo;
    }

    private function git(string $repo, string ...$args): string
    {
        return trim((new Process(['git', '--git-dir=' . $repo, ...$args]))->mustRun()->getOutput());
    }
}
