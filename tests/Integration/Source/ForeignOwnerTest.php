<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Cli\SourcesCommand;
use CodeSurface\Source\CloneTagFetcher;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\PublicRepositorySource;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * Local repos owned by another user (the instances' root-owned copies of magento-sources.git): git's own test hook
 * GIT_TEST_ASSUME_DIFFERENT_OWNER makes every repo look foreign. Clones, fetches and ls-remote from a local path must
 * still work, because the upload-pack process trusts the repo (Source\GitTransport).
 */
final class ForeignOwnerTest extends TestCase
{
    private string $base;
    private TempGitRepo $repo;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-foreign-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/tmp', 0777, true);
        $this->repo = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "hyva-themes/magento2-theme-module", "license": ["OSL-3.0"]}')
            ->commitAndTag('1.5.7');
        $this->foreign(true);
    }

    /** Symfony Process passes on variables that are in getenv() and in $_SERVER. */
    private function foreign(bool $on): void
    {
        putenv($on ? 'GIT_TEST_ASSUME_DIFFERENT_OWNER=1' : 'GIT_TEST_ASSUME_DIFFERENT_OWNER');
        if ($on) {
            $_SERVER['GIT_TEST_ASSUME_DIFFERENT_OWNER'] = '1';
        } else {
            unset($_SERVER['GIT_TEST_ASSUME_DIFFERENT_OWNER']);
        }
    }

    protected function tearDown(): void
    {
        $this->foreign(false);
        $this->repo->remove();
        Paths::removeDir($this->base);
    }

    public function testLocalTransportWorksForAForeignRepo(): void
    {
        $plain = new Process(['git', 'clone', '--quiet', '--bare', $this->repo->path, $this->base . '/plain.git']);
        $plain->run();
        self::assertFalse($plain->isSuccessful(), 'without the fix git refuses: ' . $plain->getErrorOutput());
        self::assertStringContainsString('dubious ownership', $plain->getErrorOutput());

        $t = new CommandTester(new SourcesCommand());
        $t->execute(['action' => 'add', '--package' => 'hyva-themes/magento2-theme-module', '--from' => 'file://' . $this->repo->path, '--repo' => $this->base . '/magento-sources.git']);
        self::assertStringContainsString('1 branches written', $t->getDisplay(), 'sources add from a foreign local repo (read in place)');

        $public = new PublicRepositorySource('file://' . $this->repo->path, null, $this->base . '/tmp');
        self::assertSame(['1.5.7'], $public->tags(), 'public-repo clone of a local URL');
        $public->close();

        $clone = $this->base . '/clone';
        (new Process(['git', 'clone', '--quiet', '--no-local', '--upload-pack=git -c safe.directory=* upload-pack', $this->repo->path, $clone]))->mustRun();
        $this->foreign(false); // the test's own commit in the synthetic repo
        $this->repo->write('x.txt', "x\n")->commitAndTag('1.5.8');
        $this->foreign(true);
        self::assertSame(['1.5.7', '1.5.8'], (new GitReader($clone))->remoteTags(), 'ls-remote of a foreign local origin');
        self::assertSame(['1.5.8'], (new CloneTagFetcher())->fetch($clone)['new'], 'clones fetch-tags from a foreign local origin');
    }
}
