<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Source\GitReader;

/**
 * The instance's copies of the surfaces repos as a store layer. Every `surface/<set>-<version>`
 * branch (SurfacesBranch) whose manifest names this generation is indexed (`ls-tree`, plus its manifest); a file is read with one `cat-file --batch`
 * process and kept under `<cache>/b<N>/<commit12>/<path>`, the store's own layout, so callers get plain paths. A new
 * branch commit gets a new folder; files never change in place.
 *
 * Diffs of a branch written by an older differ (`differ_version` in its manifest) are not used: they are built here.
 */
final class SurfacesRepo
{
    /** @var array<string, array{repo: string, branch: string, commit: string, oid: string}>|null store path (`<vendor>/<pkg>/…`) => where it is */
    private ?array $index = null;
    /** @var array<string, array{repo: string, branch: string, commit: string, differ_version: int, set: string, version: string, stale: bool, sha256: array<string, string>}> */
    private array $branches = [];
    /** @var array<string, array{0: resource, 1: resource, 2: resource}> repo => [process, stdin, stdout] */
    private array $batch = [];

    /** @param list<string> $repos bare repos (public, private); missing ones are skipped */
    public function __construct(private readonly array $repos, private readonly int $generation, private readonly string $cacheRoot, private readonly int $differVersion)
    {
    }

    public function __destruct()
    {
        foreach ($this->batch as [$proc, $in, $out]) {
            @fclose($in);
            @fclose($out);
            @proc_close($proc);
        }
    }

    /** @return list<string> the repos that exist */
    public function available(): array
    {
        return array_values(array_filter($this->repos, static fn (string $r): bool => is_dir($r) && (is_file("$r/HEAD") || is_dir("$r/refs"))));
    }

    public function has(string $path): bool
    {
        return isset($this->index()[$path]);
    }

    /** @return array{repo: string, branch: string, commit: string, oid: string}|null */
    public function origin(string $path): ?array
    {
        return $this->index()[$path] ?? null;
    }

    /** The file as a local path (read from git once), or null when no branch has it. */
    public function path(string $path): ?string
    {
        $o = $this->index()[$path] ?? null;
        if ($o === null) {
            return null;
        }
        $target = sprintf('%s/b%d/%s/%s', $this->cacheRoot, $this->generation, substr($o['commit'], 0, 12), $path);
        if (!is_file($target)) {
            $bytes = $this->blob($o['repo'], $o['oid']);
            if (!is_dir(dirname($target)) && !@mkdir(dirname($target), 0777, true) && !is_dir(dirname($target))) {
                throw new \RuntimeException('Cannot create ' . dirname($target));
            }
            $tmp = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
            file_put_contents($tmp, $bytes);
            rename($tmp, $target);
        }
        return $target;
    }

    /** @return list<string> every store path the repos hold for this generation (diffs of stale branches left out) */
    public function paths(): array
    {
        return array_keys($this->index());
    }

    /** @return array<string, array{repo: string, branch: string, commit: string, differ_version: int, set: string, version: string, stale: bool, sha256: array<string, string>}> branch => what doctor shows */
    public function branches(): array
    {
        $this->index();
        return $this->branches;
    }

    /** @return array<string, mixed> a branch's manifest.json, empty when unknown */
    public function manifest(string $branch): array
    {
        $b = $this->branches()[$branch] ?? null;
        return $b === null ? [] : (array) json_decode((string) (new GitReader($b['repo']))->tryRun('show', $b['commit'] . ':manifest.json'), true);
    }

    /** @return array<string, array{repo: string, branch: string, commit: string, oid: string}> */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $refs = $this->refs();
        $file = $this->indexFile($refs);
        $cached = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        if (is_array($cached) && isset($cached['index'], $cached['branches'])) {
            $this->branches = $cached['branches'];
            return $this->index = $cached['index'];
        }
        $index = [];
        foreach ($refs as [$repo, $branch, $commit]) {
            $git = new GitReader($repo);
            $manifest = json_decode((string) $git->tryRun('show', "$commit:manifest.json"), true);
            if ((int) ($manifest['builder_version'] ?? 0) !== $this->generation) {
                continue;
            }
            $differ = (int) ($manifest['differ_version'] ?? 0);
            $stale = $differ < $this->differVersion;
            $this->branches[$branch] = ['repo' => $repo, 'branch' => $branch, 'commit' => $commit, 'differ_version' => $differ, 'set' => (string) ($manifest['set'] ?? ''),
                'version' => (string) ($manifest['version'] ?? ''), 'stale' => $stale, 'sha256' => array_map('strval', (array) ($manifest['files'] ?? []))];
            foreach (explode("\n", (string) $git->tryRun('ls-tree', '-r', '--full-tree', $commit)) as $line) {
                if (preg_match('~^\d+ blob ([0-9a-f]+)\t(.+)$~', $line, $m) !== 1 || $m[2] === 'manifest.json' || ($stale && str_contains($m[2], '/diffs/'))) {
                    continue;
                }
                $index[$m[2]] ??= ['repo' => $repo, 'branch' => $branch, 'commit' => $commit, 'oid' => $m[1]];
            }
        }
        ksort($this->branches, SORT_STRING);
        if (is_dir(dirname($file)) || @mkdir(dirname($file), 0777, true)) {
            $tmp = "$file." . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmp, json_encode(['branches' => $this->branches, 'index' => $index], JSON_UNESCAPED_SLASHES)) !== false) {
                rename($tmp, $file);
            }
        }
        return $this->index = $index;
    }

    /** @return list<array{0: string, 1: string, 2: string}> repo, branch, commit of every branch of this generation */
    private function refs(): array
    {
        $refs = [];
        foreach ($this->available() as $repo) {
            $git = new GitReader($repo);
            foreach (array_filter(explode("\n", (string) $git->tryRun('for-each-ref', '--format=%(objectname) %(refname:short)', 'refs/heads/' . SurfacesBranch::PREFIX))) as $line) {
                [$commit, $branch] = explode(' ', $line, 2);
                $refs[] = [$repo, $branch, $commit];
            }
        }
        return $refs;
    }

    /** The index of a given state of refs never changes: kept on disk, rebuilt when a branch moves. @param list<array{0: string, 1: string, 2: string}> $refs */
    private function indexFile(array $refs): string
    {
        return "{$this->cacheRoot}/b{$this->generation}/index-" . substr(hash('sha256', json_encode([$refs, $this->differVersion]) ?: ''), 0, 16) . '.json';
    }

    /**
     * Removes what the current branches no longer use (after a fetch): folders of other generations, of
     * commits no branch points at any more, and old index files.
     *
     * @return list<array{path: string, bytes: int}> what was removed
     */
    public static function cleanCache(string $cacheRoot, int $generation, ?self $repo): array
    {
        $keep = [];
        $index = null;
        if ($repo !== null) {
            $refs = $repo->refs();
            foreach ($refs as [, , $commit]) {
                $keep[substr($commit, 0, 12)] = true;
            }
            $index = basename($repo->indexFile($refs));
        }
        $out = [];
        foreach (is_dir($cacheRoot) ? (scandir($cacheRoot) ?: []) : [] as $g) {
            if ($g === '.' || $g === '..') {
                continue;
            }
            if ($g !== "b$generation") {
                $out[] = "$cacheRoot/$g";
                continue;
            }
            foreach (scandir("$cacheRoot/$g") ?: [] as $e) {
                if ($e !== '.' && $e !== '..' && !isset($keep[$e]) && $e !== $index) {
                    $out[] = "$cacheRoot/$g/$e";
                }
            }
        }
        $removed = [];
        foreach ($out as $path) {
            $bytes = is_dir($path) ? (int) array_sum(array_map(static fn (\SplFileInfo $f): int => $f->isFile() ? (int) $f->getSize() : 0,
                iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)), false))) : (int) @filesize($path);
            is_dir($path) ? \CodeSurface\Support\Paths::removeDir($path) : @unlink($path);
            $removed[] = ['path' => $path, 'bytes' => $bytes];
        }
        return $removed;
    }

    /** One object through the repo's `cat-file --batch` process (started on first use, through a GitView). */
    private function blob(string $repo, string $oid): string
    {
        if (!isset($this->batch[$repo])) {
            $proc = proc_open(['git', 'cat-file', '--batch'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', \CodeSurface\Source\GitView::of($repo)->env() + getenv());
            if (!is_resource($proc)) {
                throw new \RuntimeException("Cannot read $repo");
            }
            $this->batch[$repo] = [$proc, $pipes[0], $pipes[1]];
        }
        [, $in, $out] = $this->batch[$repo];
        fwrite($in, $oid . "\n");
        fflush($in);
        $header = (string) fgets($out);
        if (preg_match('~^[0-9a-f]+ blob (\d+)$~', trim($header), $m) !== 1) {
            throw new \RuntimeException("Object $oid not readable in $repo: " . trim($header));
        }
        $size = (int) $m[1];
        $bytes = '';
        while (strlen($bytes) < $size && !feof($out)) {
            $bytes .= (string) fread($out, $size - strlen($bytes));
        }
        fgets($out); // the newline after the object
        return $bytes;
    }
}
