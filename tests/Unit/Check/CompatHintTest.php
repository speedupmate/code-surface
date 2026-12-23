<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\CheckService;
use PHPUnit\Framework\TestCase;

/** What resolves an unresolved compat layer, by the state of the clone and its remote. */
final class CompatHintTest extends TestCase
{
    private const MSG = 'No magewirephp/magewire version satisfies ~3.8.0 together with acme/compat 1.0.2';

    public function testForkWithEveryTagOfItsRemote(): void
    {
        $tags = ['1.13.4', '3.7.1', '3.7.2'];
        $hint = CheckService::compatHintFor(self::MSG, '/app/local-packages/magewire', $tags, $tags, 'git@github.com:acme/magewire.git', 'https://github.com/magewirephp/magewire');
        self::assertSame('The clone of magewirephp/magewire (/app/local-packages/magewire) already has every tag of its remote acme/magewire, which has no version satisfying ~3.8.0; '
            . "fetching cannot help. The package's upstream is magewirephp/magewire (https://github.com/magewirephp/magewire): point the clone at it, or remove the clone so the tool reads the upstream, with the instance owner's OK.", $hint);
    }

    public function testMissingOrUnknownTagsMeanFetch(): void
    {
        $fetch = 'Fetching the missing tags (`clones fetch-tags`, with the instance owner\'s OK) and checking again resolves it.';
        self::assertSame($fetch, CheckService::compatHintFor(self::MSG, '/c', ['3.7.2'], ['3.7.2', '3.8.1'], 'https://github.com/magewirephp/magewire', null), 'the remote has more');
        self::assertStringStartsWith($fetch . ' (Whether its remote has them is unknown', CheckService::compatHintFor(self::MSG, '/c', ['3.7.2'], null, null, null));
        self::assertSame($fetch, CheckService::compatHintFor(self::MSG, null, [], null, null, null), 'not a clone (public source)');
        self::assertStringEndsWith('Its versions come from another remote; ask the instance owner.', CheckService::compatHintFor(self::MSG, '/c', ['3.7.2'], ['3.7.2'], 'https://github.com/magewirephp/magewire.git', 'https://github.com/magewirephp/magewire'),
            'the clone already tracks the upstream: no other remote to name');
    }

    /** shop-square, 2026-12-21: the origin of a fork clone is read with an allow-listed subcommand (was `git remote`, which threw). */
    public function testOriginOfAForkClone(): void
    {
        $base = (string) realpath(sys_get_temp_dir()) . '/code-surface-origin-' . bin2hex(random_bytes(4));
        mkdir($base);
        $repo = \CodeSurface\Tests\Support\TempGitRepo::create($base)->write('composer.json', '{"name": "magewirephp/magewire"}')->commitAndTag('3.7.2');
        try {
            self::assertNull(CheckService::originOf($repo->path), 'no origin');
            $repo->git('remote', 'add', 'origin', 'git@github.com:acme/magewire.git');
            self::assertSame('git@github.com:acme/magewire.git', CheckService::originOf($repo->path));
        } finally {
            $repo->remove();
            \CodeSurface\Support\Paths::removeDir($base);
        }
    }

    /** Every literal git subcommand the tool runs through GitReader is on its read-only allow-list (the class of the shop-square bug). */
    public function testEveryGitSubcommandInSrcIsAllowListed(): void
    {
        $used = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(\CodeSurface\Support\Paths::toolRoot() . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with((string) $f, '.php') && preg_match_all("~->(?:run|tryRun)\('([a-z-]+)'~", (string) file_get_contents((string) $f), $m) > 0) {
                foreach ($m[1] as $sub) {
                    $used[$sub][] = basename((string) $f);
                }
            }
        }
        self::assertNotSame([], $used);
        foreach ($used as $sub => $files) {
            self::assertContains($sub, \CodeSurface\Source\GitReader::ALLOWED, "git $sub in " . implode(', ', array_unique($files)) . ' is not allow-listed: it throws against every clone');
        }
    }
}

