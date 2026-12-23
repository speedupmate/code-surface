<?php

declare(strict_types=1);

namespace CodeSurface\Support;

use CodeSurface\Source\MaterialisedVersion;

/**
 * Files that decide which code the tool runs and are not part of it: config.php and rule packs. Only when they belong
 * to somebody whose code runs here anyway (the current user, root, the owner of the tool or of the named application)
 * and nobody else can write them. The folders above them are often writable for the web server's group, so a file or a
 * whole pack can be swapped at any time: what was checked is what was read through the same open file, and a pack runs
 * from a private copy of it, never from its own folder.
 */
final class TrustedCode
{
    /** @var array<string, string> hash of a pack's files => its copy, removed when the process ends */
    private static array $copies = [];

    /** @param list<int> $owners user ids trusted besides the current user and root */
    public static function read(string $file, array $owners = []): string
    {
        $h = is_file($file) ? @fopen($file, 'rb') : false;
        if ($h === false) {
            throw new \InvalidArgumentException("Cannot read $file");
        }
        try {
            self::assert($file, (array) fstat($h), $owners);
            return (string) stream_get_contents($h);
        } finally {
            fclose($h);
        }
    }

    /**
     * Checks every file and folder of a pack and copies it (without .git) into a new folder only this user can enter.
     *
     * @param list<int> $owners
     */
    public static function copyOf(string $folder, array $owners = []): string
    {
        $files = $dirs = [];
        self::collect($folder, '', $owners, $files, $dirs);
        foreach ($dirs as $path => $seen) {
            if (self::identity($path) !== $seen) {
                throw new \InvalidArgumentException("$path changed while it was read: refusing to run the rule pack");
            }
        }
        ksort($files, SORT_STRING);
        $key = hash('sha256', serialize($files));
        if (!isset(self::$copies[$key]) || !is_dir(self::$copies[$key])) {
            $copy = (string) realpath(sys_get_temp_dir()) . '/code-surface-pack-' . bin2hex(random_bytes(8));
            if (!mkdir($copy, 0700)) {
                throw new \RuntimeException("Cannot create $copy");
            }
            MaterialisedVersion::track($copy);
            foreach ($files as $path => $content) {
                if (!is_dir(dirname("$copy/$path"))) {
                    mkdir(dirname("$copy/$path"), 0700, true);
                }
                if (file_put_contents("$copy/$path", $content) !== strlen($content)) {
                    throw new \RuntimeException("Cannot write $copy/$path");
                }
            }
            self::$copies[$key] = $copy;
        }
        return self::$copies[$key];
    }

    public static function user(): int
    {
        return function_exists('posix_geteuid') ? posix_geteuid() : (int) getmyuid();
    }

    /**
     * @param list<int> $owners
     * @param array<string, string> $files
     * @param array<string, list<int>> $dirs
     */
    private static function collect(string $root, string $below, array $owners, array &$files, array &$dirs): void
    {
        $dir = rtrim("$root/$below", '/');
        clearstatcache(true);
        $stat = @stat($dir);
        if ($stat === false) {
            throw new \InvalidArgumentException("Cannot read $dir");
        }
        self::assert($dir, $stat, $owners);
        $dirs[$dir] = [$stat['dev'], $stat['ino'], $stat['ctime']]; // of the same stat the checks used
        foreach (scandir($dir) ?: [] as $name) {
            $path = "$dir/$name";
            if ($name === '.' || $name === '..' || $name === '.git') {
                continue;
            }
            if (is_link($path) && !is_file($path)) {
                throw new \InvalidArgumentException("$path is a link to a folder: refusing to run a rule pack that holds one");
            }
            if (is_dir($path)) {
                self::collect($root, ltrim("$below/$name", '/'), $owners, $files, $dirs);
            } else {
                $files[ltrim("$below/$name", '/')] = self::read($path, $owners);
            }
        }
    }

    /** @return list<int> differs once the folder was moved, replaced or changed */
    private static function identity(string $dir): array
    {
        clearstatcache(true);
        $s = @stat($dir);
        return $s === false ? [] : [$s['dev'], $s['ino'], $s['ctime']];
    }

    /** @param array<array-key, mixed> $stat @param list<int> $owners */
    private static function assert(string $path, array $stat, array $owners): void
    {
        $owner = (int) ($stat['uid'] ?? -1);
        $mode = (int) ($stat['mode'] ?? 0777);
        if (!in_array($owner, [self::user(), 0, ...$owners], true)) {
            $name = function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? $owner) : $owner;
            throw new \InvalidArgumentException("$path belongs to $name: refusing to use it (it must belong to you, root, or the owner of the application or the tool)");
        }
        if (($mode & 0022) !== 0) {
            throw new \InvalidArgumentException(sprintf('Others can write %s (mode %04o): refusing to use it. Fix: chmod go-w %s', $path, $mode & 07777, $path));
        }
    }
}
