<?php

declare(strict_types=1);

namespace CodeSurface\Runtime;

/**
 * Users and groups from /etc/passwd and /etc/group (no posix extension needed, works on Alpine), to tell whether
 * another user (ai, magento) can write a folder of the data folder (doctor).
 */
final class Accounts
{
    /** @var array<string, array{uid: int, gid: int}> */
    private array $users = [];
    /** @var array<int, array{name: string, members: list<string>}> */
    private array $groups = [];

    public function __construct(string $passwd = '/etc/passwd', string $group = '/etc/group')
    {
        foreach (self::lines($passwd) as $f) {
            if (count($f) >= 4) {
                $this->users[$f[0]] = ['uid' => (int) $f[2], 'gid' => (int) $f[3]];
            }
        }
        foreach (self::lines($group) as $f) {
            if (count($f) >= 3) {
                $this->groups[(int) $f[2]] = ['name' => $f[0], 'members' => array_values(array_filter(explode(',', $f[3] ?? ''), static fn (string $m): bool => $m !== ''))];
            }
        }
    }

    public function exists(string $user): bool
    {
        return isset($this->users[$user]);
    }

    public function userName(int $uid): ?string
    {
        foreach ($this->users as $name => $u) {
            if ($u['uid'] === $uid) {
                return $name;
            }
        }
        return null;
    }

    public function groupName(int $gid): string
    {
        return $this->groups[$gid]['name'] ?? (string) $gid;
    }

    public function gid(string $group): ?int
    {
        foreach ($this->groups as $gid => $g) {
            if ($g['name'] === $group) {
                return $gid;
            }
        }
        return ctype_digit($group) ? (int) $group : null;
    }

    /** @return list<int> primary group and supplementary groups */
    public function groupsOf(string $user): array
    {
        if (!isset($this->users[$user])) {
            return [];
        }
        $out = [$this->users[$user]['gid']];
        foreach ($this->groups as $gid => $g) {
            if (in_array($user, $g['members'], true)) {
                $out[] = $gid;
            }
        }
        return array_values(array_unique($out));
    }

    /** Whether $user may create files in the existing folder $dir (owner, group or other write bit). */
    /** Whether $user may write $path (a folder: create and delete entries in it; a file: rewrite it), by its mode bits. */
    public function canWrite(string $user, string $dir): bool
    {
        if (!isset($this->users[$user]) || !file_exists($dir)) {
            return false;
        }
        $uid = $this->users[$user]['uid'];
        if ($uid === 0) {
            return true;
        }
        $mode = (int) fileperms($dir);
        if ($uid === fileowner($dir)) {
            return ($mode & 0200) !== 0;
        }
        if (in_array(filegroup($dir), $this->groupsOf($user), true)) {
            return ($mode & 0020) !== 0;
        }
        return ($mode & 0002) !== 0;
    }

    /** @return list<list<string>> */
    private static function lines(string $file): array
    {
        $out = [];
        foreach (is_readable($file) ? (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
            if ($line[0] !== '#') {
                $out[] = explode(':', $line);
            }
        }
        return $out;
    }
}
