<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Runtime;

use CodeSurface\Cli\DoctorCommand;
use CodeSurface\Runtime\Accounts;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/**
 * Rollout bug in shop-paypal: Magento's var/ is not setgid, so the data folder got magento:magento and ai could
 * not write. The data folder, store, reports and notes now get the application root's group, setgid and g+w,
 * and doctor checks every writer.
 */
final class SharedDataFolderTest extends TestCase
{
    private string $base;
    private int $shared;

    protected function setUp(): void
    {
        $others = array_values(array_diff(posix_getgroups() ?: [], [posix_getegid()]));
        if ($others === []) {
            self::markTestSkipped('needs a supplementary group to stand for www-data');
        }
        $this->shared = $others[0];
        $this->base = sys_get_temp_dir() . '/code-surface-group-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/app/app/etc', 0777, true);
        touch($this->base . '/app/app/etc/env.php');
        mkdir($this->base . '/app/var', 0755);            // like Magento: no setgid, the owner's group
        mkdir($this->base . '/toolset', 0777, true);
        chgrp($this->base . '/app', $this->shared);         // the application root's group (www-data)
        chgrp($this->base . '/app/var', posix_getegid());
        $this->base = (string) realpath($this->base);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            Paths::removeDir($this->base);
        }
    }

    /** The bits sharing needs: setgid and group rwx (`2070`), independent of the umask's other bits. */
    private static function shared(string $dir): string
    {
        clearstatcache(true, $dir);
        return sprintf('%04o', fileperms($dir) & 02070);
    }

    public function testCreatedFoldersGetTheAppGroupWithSetgid(): void
    {
        $rc = RuntimeConfig::resolve(['app-root' => $this->base . '/app'], [], '/', $this->base . '/toolset');
        self::assertSame($this->shared, $rc->group);
        $rc->store();
        $rc->checks();
        foreach (['var/code-surface', 'var/code-surface/store', 'var/code-surface/checks'] as $d) {
            $dir = $this->base . "/app/$d";
            self::assertSame($this->shared, filegroup($dir), "$d has the app root's group");
            self::assertSame('2070', self::shared($dir), "$d is setgid and group-writable (other bits follow the umask)");
        }
        mkdir($this->base . '/app/var/code-surface/store/b3', 0777);
        self::assertSame($this->shared, filegroup($this->base . '/app/var/code-surface/store/b3'), 'subfolders inherit the group');
    }

    public function testExistingFolderOfOursIsRepaired(): void
    {
        $data = $this->base . '/app/var/code-surface';
        mkdir($data, 0755);
        chgrp($data, posix_getegid());
        $rc = RuntimeConfig::resolve(['app-root' => $this->base . '/app'], [], '/', $this->base . '/toolset');
        $rc->store();
        self::assertSame($this->shared, filegroup($data));
        self::assertSame('2070', self::shared($data));
    }

    public function testDoctorChecksEveryWriter(): void
    {
        $me = (string) posix_getpwuid(posix_geteuid())['name'];
        $passwd = $this->base . '/passwd';
        $group = $this->base . '/group';
        file_put_contents($passwd, "$me:x:" . posix_geteuid() . ':' . posix_getegid() . ":::\nai:x:64999:64999:::\n");
        file_put_contents($group, "shared:x:{$this->shared}:$me,ai\n");
        $accounts = new Accounts($passwd, $group);
        $rc = RuntimeConfig::resolve(['app-root' => $this->base . '/app'], ['CODE_SURFACE_WRITERS' => "$me,ai,nobody-here"], '/', $this->base . '/toolset');

        $before = self::byName(DoctorCommand::writerChecks($rc, $accounts));
        self::assertSame('ok', $before['writers data folder'][0], 'not created yet: both writers are in the group');
        self::assertSame('warn', $before['writer nobody-here'][0]);

        $rc->store();
        $ok = self::byName(DoctorCommand::writerChecks($rc, $accounts));
        self::assertSame(['ok', "writable by $me, ai"], $ok['writers store']);

        $data = $this->base . '/app/var/code-surface';
        chgrp($data, posix_getegid());
        chmod($data, 0755);                                  // the rollout state: owner's group, no setgid
        $bad = self::byName(DoctorCommand::writerChecks($rc, $accounts));
        self::assertSame('fail', $bad['writers data folder'][0]);
        self::assertStringContainsString('ai cannot write', $bad['writers data folder'][1]);
        self::assertStringContainsString('no setgid', $bad['writers data folder'][1]);
        self::assertStringContainsString('chgrp -R shared', $bad['writers data folder'][1]);
    }

    /**
     * Doctor names entries below the data folder that a writer cannot write (leftovers from before the group
     * fix). Every fixture entry gets an explicit mode, so the result does not depend on the user (root in the release
     * build) or the umask the suite runs under.
     */
    public function testDoctorFlagsEntriesWritersCannotWrite(): void
    {
        $umask = umask(0002);
        try {
            $me = (string) posix_getpwuid(posix_geteuid())['name'];
            $passwd = $this->base . '/passwd';
            $group = $this->base . '/group';
            file_put_contents($passwd, "$me:x:" . posix_geteuid() . ':' . posix_getegid() . ":::\nai:x:64999:64999:::\n");
            file_put_contents($group, "shared:x:{$this->shared}:$me,ai\n");
            $accounts = new Accounts($passwd, $group);
            $rc = RuntimeConfig::resolve(['app-root' => $this->base . '/app'], ['CODE_SURFACE_WRITERS' => "$me,ai"], '/', $this->base . '/toolset');
            $store = $rc->store();
            $ok = self::byName(DoctorCommand::writerChecks($rc, $accounts));
            self::assertSame('ok', $ok['writers data tree'][0], $ok['writers data tree'][1]);

            $old = "$store/b3/acme/pkg/diffs/1.0.0..2.0.0";
            self::dirs($store, 'b3/acme/pkg/diffs/1.0.0..2.0.0', 02775);
            chmod($old, 02755);                                  // like the shop-payone leftover: no group write
            file_put_contents("$old/diff.json", '{}');
            chmod("$old/diff.json", 0644);
            self::dirs($store, 'notes/.git/objects/ab', 02775);
            file_put_contents("$store/notes/.git/objects/ab/cd", 'x');
            chmod("$store/notes/.git/objects/ab/cd", 0444);      // git objects are read-only by design: not flagged
            $bad = self::byName(DoctorCommand::writerChecks($rc, $accounts));
            self::assertSame('warn', $bad['writers data tree'][0]);
            $detail = $bad['writers data tree'][1];
            self::assertStringStartsWith('2 entries below the data folder', $detail, $detail);
            self::assertStringContainsString("store/b3/acme/pkg/diffs/1.0.0..2.0.0 ($me:shared 2755; ai cannot write)", $detail);
            self::assertStringContainsString("store/b3/acme/pkg/diffs/1.0.0..2.0.0/diff.json ($me:shared 0644; ai cannot write)", $detail);
            self::assertStringNotContainsString('objects', $detail);
            self::assertStringContainsString('chmod -R g+w', $detail);
        } finally {
            umask($umask);
        }
    }

    /** Creates each folder of $rel below $root with $mode set explicitly (mkdir modes are cut by the umask). */
    private static function dirs(string $root, string $rel, int $mode): void
    {
        $path = $root;
        foreach (explode('/', $rel) as $part) {
            $path .= '/' . $part;
            if (!is_dir($path)) {
                mkdir($path);
            }
            chmod($path, $mode);
        }
    }

    /** @param list<array{0: string, 1: string, 2: string}> $checks @return array<string, array{0: string, 1: string}> */
    private static function byName(array $checks): array
    {
        $out = [];
        foreach ($checks as [$name, $status, $detail]) {
            $out[$name] = [$status, $detail];
        }
        return $out;
    }
}
