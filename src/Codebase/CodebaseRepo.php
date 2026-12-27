<?php

declare(strict_types=1);

namespace CodeSurface\Codebase;

use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\GitError;
use CodeSurface\Source\GitReader;
use CodeSurface\Store\SurfacesBranch;

/**
 * The indexes of codebases in one or more bare Git repositories, one branch each: `surface/<name>` with the files of CodebaseIndexer
 * and a `manifest.json`. By default these are the private surfaces repo and the other private ones in its folder. When two of them
 * have the same codebase, the first one counts.
 */
final class CodebaseRepo
{
    public const PREFIX = SurfacesBranch::PREFIX;
    public const FILES = ['uses', 'offers', 'check'];
    /** What a reader has to know before "nobody" or "only these" is an answer. */
    public const LIMITS = 'The index has names, signatures and places, not what a method does inside: for that, read the file in the codebase. Not in it: CSS, tests, third-party code in vendor/, names built at run time. Calls on an object of unknown class are listed as untyped-call ?::method, so search for the method name alone, too, before you say that nobody calls it.';

    /**
     * Words that say what a line is: they stand at its start (`plugin`, `cron-job`) or at the start of its name (`di` `plugin:global/…`).
     * Words with a wider meaning (`class`, `table`) are not in the list: both a use and a declaration can be meant.
     */
    private const TYPES = ['acl', 'cron', 'extends', 'graphql', 'implements', 'observer', 'plugin', 'preference', 'queue', 'requires', 'webapi'];

    /** @var array<string, GitReader>|null codebase => the repository that has it */
    private ?array $where = null;

    /** @param list<string> $repos */
    public function __construct(private readonly array $repos)
    {
    }

    /** All private repositories with indexes: the configured one first, then those beside it. */
    public static function of(RuntimeConfig $rc): self
    {
        return new self(self::paths($rc->surfacesRepoPrivate));
    }

    /** @return list<string> $repo, and the other private repositories in its folder, by name */
    public static function paths(string $repo): array
    {
        $dir = dirname($repo);
        $beside = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $f) {
            if (str_ends_with($f, '.git') && self::isPrivate($f) && $f !== basename($repo) && is_dir("$dir/$f")) {
                $beside[] = "$dir/$f";
            }
        }
        return [$repo, ...$beside];
    }

    /** Only a repository whose name says so may hold the names of private code. */
    public static function isPrivate(string $repo): bool
    {
        return preg_match('~(^|-)private$~', basename($repo, '.git')) === 1;
    }

    public static function isName(string $name): bool
    {
        return preg_match('~^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_-]+)*$~', $name) === 1 && !str_ends_with($name, '.lock');
    }

    /** What a found line is, and its codebase with file and line. @return array{0: string, 1: string} */
    private static function whatAndPlace(string $line): array
    {
        [$where, $text] = explode("\0", $line, 2) + [1 => ''];
        $columns = explode("\t", $text);
        return [strtolower($columns[0]), substr($where, 0, (int) strrpos($where, ':')) . ' ' . end($columns)];
    }

    /** Whether a found line (`<ref>:<file>\0<what>\t<name>\t…`) is of all these types. @param list<string> $types */
    private static function isOf(string $line, array $types): bool
    {
        [$what, $name] = explode("\t", strtolower(explode("\0", $line, 2)[1] ?? ''), 3) + [1 => ''];
        foreach ($types as $t) {
            if ($what !== $t && !str_starts_with($what, "$t-") && !str_starts_with($name, "$t:")) {
                return false;
            }
        }
        return true;
    }

    /** @return list<string> codebases, by name */
    public function names(): array
    {
        return array_map(strval(...), array_keys($this->where()));
    }

    /** @return array<string, GitReader> */
    private function where(): array
    {
        if ($this->where === null) {
            $this->where = [];
            foreach ($this->repos as $repo) {
                $git = new GitReader($repo);
                foreach (is_dir($repo) ? array_keys(SurfacesBranch::all($git, true)) : [] as $branch) {
                    $this->where[substr($branch, strlen(self::PREFIX))] ??= $git;
                }
            }
            ksort($this->where, SORT_STRING);
        }
        return $this->where;
    }

    /** @return array<string, mixed> */
    public function manifest(string $name): array
    {
        return (array) json_decode(($this->where()[$name] ?? throw new \InvalidArgumentException("No index of a codebase $name"))->run('show', 'refs/heads/' . self::PREFIX . "$name:manifest.json"), true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * Lines that contain every word, in any case, per codebase. Every codebase with a hit is named, with all its hits counted;
     * only the lines shown are limited, those of the first of $files first. When no line has all words, `words` says how many
     * lines each word has on its own.
     *
     * @param list<string> $words
     * @param list<string> $files of FILES
     * @param string|null $codebase only codebases whose name contains this
     * @return array{searched: int, total: int, codebases: array<string, array{total: int, lines: list<string>}>, words?: array<string, int>}
     */
    public function find(array $words, array $files, ?string $codebase = null, int $limit = 5): array
    {
        $names = array_values(array_filter($this->names(), static fn (string $n): bool => $codebase === null || str_contains($n, strtolower($codebase))));
        $out = [];
        $lines = [];
        $total = 0;
        $pattern = [];
        // `plugin X` means plugins of X, not every line with the word plugin in a name, unless there are none
        $types = array_values(array_intersect(array_map(strtolower(...), $words), self::TYPES));
        $typed = false;
        foreach ($words as $w) {
            array_push($pattern, ...($pattern === [] ? [] : ['--and']), ...['-e', $w]);
        }
        $rows = [];
        $parts = [];
        foreach ($pattern === [] ? [] : $names as $n) {
            $git = $this->where()[$n];
            $parts[spl_object_id($git)] ??= [$git, []];
            $parts[spl_object_id($git)][1][] = $n;
        }
        foreach ($parts as [$git, $in]) {
            foreach (array_chunk($in, 200) as $some) {
                $refs = array_map(static fn (string $n): string => 'refs/heads/' . self::PREFIX . $n, $some);
                try {
                    $found = $git->run('grep', '-z', '-I', '-i', '-F', ...$pattern, ...$refs, ...['--'], ...array_map(static fn (string $f): string => "$f.tsv", $files));
                } catch (GitError $e) {
                    if ($e->getCode() === 1) {
                        continue; // no line matches
                    }
                    throw $e;
                }
                array_push($rows, ...explode("\n", rtrim($found, "\n")));
            }
        }
        foreach ($types === [] ? [] : $rows as $line) {
            if (self::isOf($line, $types)) {
                $typed = true;
                break;
            }
        }
        // what a codebase declares is also listed as used, at the same place but without details: once is enough
        $declared = [];
        foreach ($typed ? $rows : [] as $line) {
            [$what, $place] = self::whatAndPlace($line);
            $declared += in_array($what, $types, true) ? [$place => true] : [];
        }
        foreach ($rows as $line) {
            if ($typed) {
                [$what, $place] = self::whatAndPlace($line);
                if (!self::isOf($line, $types) || (isset($declared[$place]) && !in_array($what, $types, true) && str_contains($what, '-') && in_array(explode('-', $what)[0], $types, true))) {
                    continue;
                }
            }
            [$where, $text] = explode("\0", $line, 2) + [1 => ''];
            [$ref, $file] = explode(':', $where, 2);
            $name = substr($ref, strlen('refs/heads/' . self::PREFIX));
            $total++;
            $out[$name] ??= ['total' => 0, 'lines' => []];
            $out[$name]['total']++;
            if (count($lines[$name][$file] ?? []) < $limit) {
                $lines[$name][$file][] = (string) preg_replace('~ {2,}~', ' ', strtr($text, "\t", ' '));
            }
        }
        foreach ($lines as $name => $byFile) {
            $out[$name]['lines'] = array_slice(array_merge(...array_map(static fn (string $f): array => $byFile["$f.tsv"] ?? [], $files)), 0, $limit);
        }
        ksort($out, SORT_STRING);
        return ['searched' => count($names), 'total' => $total, 'codebases' => $out]
            + ($total === 0 && count($words) > 1 ? ['words' => array_combine($words, array_map(fn (string $w): int => $this->find([$w], $files, $codebase, 0)['total'], $words))] : []);
    }
}
