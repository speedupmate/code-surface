<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Source\GitReader;
use CodeSurface\Source\GitView;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** GitReader reads a repository owned by another user without any safe.directory config of the caller. */
final class GitReaderOwnershipTest extends TestCase
{
    public function testForeignOwnedRepositoryIsReadable(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n")->commitAndTag('1.0.0');
        try {
            $env = ['GIT_TEST_ASSUME_DIFFERENT_OWNER' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null'];
            $plain = new Process(['git', '-C', $repo->path, 'rev-parse', 'HEAD'], null, $env);
            $plain->run();
            self::assertStringContainsString('dubious ownership', $plain->getErrorOutput(), 'precondition: git refuses foreign-owned repositories');

            foreach ($env as $k => $v) {
                putenv("$k=$v");
                $_ENV[$k] = $_SERVER[$k] = $v;
            }
            $git = new GitReader($repo->path);
            self::assertMatchesRegularExpression('~^[0-9a-f]{40}$~', trim($git->run('rev-parse', 'HEAD')));
            self::assertSame("1.0.0\n", $git->run('tag', '--list'));
            self::assertSame("a\n", $git->run('show', 'refs/tags/1.0.0:a.txt'));
        } finally {
            foreach (['GIT_TEST_ASSUME_DIFFERENT_OWNER', 'GIT_CONFIG_GLOBAL'] as $k) {
                putenv($k);
                unset($_ENV[$k], $_SERVER[$k]);
            }
            $repo->remove();
        }
    }

    public function testReadsThroughAGitFolderOfItsOwn(): void
    {
        $repo = TempGitRepo::create()->write('a.txt', "a\n")->commitAndTag('1.0.0');
        try {
            $env = GitView::of($repo->path)->env();
            self::assertNotSame(realpath($repo->path . '/.git'), $env['GIT_DIR'], 'a git folder of our own');
            self::assertSame(realpath($repo->path . '/.git/objects'), $env['GIT_OBJECT_DIRECTORY']);
            self::assertSame(0700, fileperms($env['GIT_DIR']) & 0777);
        } finally {
            $repo->remove();
        }
    }
}
