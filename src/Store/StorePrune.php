<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Support\Paths;

/**
 * Old store generations. Generations are never modified; a new builder version writes a new `b<N>` and
 * nothing reads older ones. Only generations older than the current one can be deleted, never the current or a newer
 * one (from a newer tool), and only on request: the plan is a dry run.
 */
final class StorePrune
{
    public function __construct(private readonly string $storeRoot, private readonly int $current)
    {
    }

    /** @return list<array{generation: int, path: string, bytes: int, status: string}> status: older, current, newer, link */
    public function plan(): array
    {
        $out = [];
        foreach (is_dir($this->storeRoot) ? (scandir($this->storeRoot) ?: []) : [] as $name) {
            if (preg_match('~^b([1-9][0-9]*)$~', $name, $m) !== 1 || !is_dir("{$this->storeRoot}/$name")) {
                continue;
            }
            $path = "{$this->storeRoot}/$name";
            $n = (int) $m[1];
            $status = is_link($path) ? 'link' : ($n < $this->current ? 'older' : ($n === $this->current ? 'current' : 'newer'));
            $out[] = ['generation' => $n, 'path' => $path, 'bytes' => is_link($path) ? 0 : self::bytes($path), 'status' => $status];
        }
        usort($out, static fn (array $a, array $b): int => $a['generation'] <=> $b['generation']);
        return $out;
    }

    /**
     * Local Magento core files the shared core store holds with the same sha256: snapshots and diffs built
     * here before the shared store was attached. Only under `b<N>/magento/`, never anything else.
     *
     * @return list<array{path: string, bytes: int}>
     */
    public function sharedDuplicates(string $coreStore): array
    {
        $manifest = json_decode((string) @file_get_contents($coreStore . '/manifest.json'), true);
        if (!is_array($manifest) || ($manifest['builder_version'] ?? null) !== $this->current) {
            return [];
        }
        return $this->duplicatesOf((array) $manifest['files'], 'magento');
    }

    /**
     * Local files of this generation the surfaces repos hold with the same sha256 (from the branch
     * manifests; diffs of branches written by an older differ do not count).
     *
     * @return list<array{path: string, bytes: int}>
     */
    public function repoDuplicates(SurfacesRepo $repo): array
    {
        $files = [];
        foreach ($repo->branches() as $b) {
            foreach ($b['sha256'] as $rel => $sha) {
                if (!$b['stale'] || !str_contains($rel, '/diffs/')) {
                    $files["b{$this->current}/$rel"] = $sha;
                }
            }
        }
        return $this->duplicatesOf($files, null);
    }

    /**
     * @param array<string, string> $files store path (`b<N>/…`) => sha256
     * @return list<array{path: string, bytes: int}>
     */
    private function duplicatesOf(array $files, ?string $vendor): array
    {
        $gen = 'b' . $this->current;
        $dir = "{$this->storeRoot}/$gen" . ($vendor === null ? '' : "/$vendor");
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($this->storeRoot) + 1);
            if ($f->isFile() && !$f->isLink() && isset($files[$rel]) && $files[$rel] === hash_file('sha256', $f->getPathname())) {
                $out[] = ['bytes' => (int) $f->getSize(), 'path' => $f->getPathname()];
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $out;
    }

    /** Deletes the given files, then the folders left empty under `b<N>/`; one log line. @param list<array{path: string, bytes: int}> $files */
    public function removeDuplicates(array $files, string $log, string $what = 'the shared core store holds'): int
    {
        $base = "{$this->storeRoot}/b{$this->current}";
        foreach ($files as $f) {
            if (!str_starts_with($f['path'], $base . '/') || !@unlink($f['path'])) {
                throw new \RuntimeException("Could not delete {$f['path']}");
            }
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $d) {
            if ($d->isDir() && !$d->isLink() && (scandir($d->getPathname()) ?: []) === ['.', '..']) {
                @rmdir($d->getPathname());
            }
        }
        $bytes = array_sum(array_column($files, 'bytes'));
        file_put_contents($log, sprintf("%s removed %d local files (%d bytes) %s, by %s\n", gmdate('Y-m-d\TH:i:s\Z'), count($files), $bytes, $what, self::user()), FILE_APPEND | LOCK_EX);
        return $bytes;
    }

    /**
     * What would stop the current user from deleting the chosen older generations (all older ones when $only is
     * null): folders it cannot write or enter (their entries cannot be removed), and the store root itself. Checked
     * before anything is deleted, so a prune never stops half way.
     *
     * @param list<int>|null $only
     * @return list<array{path: string, owner: string, group: string, mode: string, writable_by: string}>
     */
    public function blockers(?array $only): array
    {
        $out = [];
        $chosen = array_filter($this->plan(), static fn (array $g): bool => $g['status'] === 'older' && ($only === null || in_array($g['generation'], $only, true)));
        if ($chosen !== [] && !self::usable($this->storeRoot)) {
            $out[] = self::describe($this->storeRoot);
        }
        foreach ($chosen as $g) {
            $dirs = [$g['path']];
            if (self::usable($g['path'])) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($g['path'], \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
                foreach ($it as $f) {
                    if ($f->isDir() && !$f->isLink()) {
                        $dirs[] = $f->getPathname();
                    }
                }
            }
            foreach ($dirs as $d) {
                if (!self::usable($d)) {
                    $out[] = self::describe($d);
                }
            }
        }
        return $out;
    }

    private static function usable(string $dir): bool
    {
        return is_writable($dir) && is_readable($dir) && is_executable($dir);
    }

    /** @return array{path: string, owner: string, group: string, mode: string, writable_by: string} */
    private static function describe(string $path): array
    {
        $mode = (int) fileperms($path);
        $owner = self::name((int) fileowner($path), 'user');
        $group = self::name((int) filegroup($path), 'group');
        $who = array_values(array_filter([
            ($mode & 0200) !== 0 ? "$owner (owner)" : null,
            ($mode & 0020) !== 0 ? "members of $group" : null,
            ($mode & 0002) !== 0 ? 'everyone' : null,
        ]));
        return ['path' => $path, 'owner' => $owner, 'group' => $group, 'mode' => sprintf('%04o', $mode & 07777),
            'writable_by' => $who === [] ? "root only ($owner can chmod u+w first)" : implode(', ', $who)];
    }

    private static function name(int $id, string $kind): string
    {
        $info = function_exists('posix_getpwuid') ? ($kind === 'user' ? posix_getpwuid($id) : posix_getgrgid($id)) : false;
        return is_array($info) ? (string) $info['name'] : (string) $id;
    }

    /**
     * Deletes the chosen older generations (all older ones when $only is null) and logs a line per deletion. Nothing
     * is deleted when blockers() finds a path the current user cannot delete (PruneBlocked).
     *
     * @param list<int>|null $only
     * @return list<array{generation: int, path: string, bytes: int, status: string}> the deleted generations
     */
    public function apply(?array $only, string $log): array
    {
        $blockers = $this->blockers($only);
        if ($blockers !== []) {
            throw new PruneBlocked($blockers);
        }
        $deleted = [];
        foreach ($this->plan() as $g) {
            if ($g['status'] !== 'older' || ($only !== null && !in_array($g['generation'], $only, true))) {
                continue;
            }
            Paths::removeDir($g['path']);
            if (is_dir($g['path'])) {
                throw new \RuntimeException("Could not delete {$g['path']}");
            }
            file_put_contents($log, sprintf("%s pruned b%d (%d bytes) %s by %s\n", gmdate('Y-m-d\TH:i:s\Z'), $g['generation'], $g['bytes'], $g['path'], self::user()), FILE_APPEND | LOCK_EX);
            $deleted[] = $g;
        }
        return $deleted;
    }

    private static function bytes(string $dir): int
    {
        $sum = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile() && !$f->isLink()) {
                $sum += $f->getSize();
            }
        }
        return $sum;
    }

    private static function user(): string
    {
        $info = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid()) : false;
        return is_array($info) ? (string) $info['name'] : (string) getmypid();
    }
}
