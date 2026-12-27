<?php

declare(strict_types=1);

namespace CodeSurface\Codebase;

use CodeSurface\Source\GitError;
use CodeSurface\Source\GitReader;
use CodeSurface\Store\SurfacesBranch;

/**
 * The indexes of codebases in a bare Git repository, one branch each: `surface/<name>` with the files of CodebaseIndexer and a
 * `manifest.json`. By default this is the private surfaces repo, next to its releases.
 */
final class CodebaseRepo
{
    public const PREFIX = SurfacesBranch::PREFIX;
    public const FILES = ['uses', 'offers', 'check'];
    /** What a reader has to know before "nobody" or "only these" is an answer. */
    public const LIMITS = 'The index has names, signatures and places, not what a method does inside: for that, read the file in the codebase. Not in it: tests, third-party code in vendor/, names built at run time. Calls on an object of unknown class are listed as untyped-call ?::method, so search for the method name alone, too, before you say that nobody calls it.';

    private readonly GitReader $git;

    public function __construct(public readonly string $repo)
    {
        $this->git = new GitReader($repo);
    }

    public static function isName(string $name): bool
    {
        return preg_match('~^[a-z0-9][a-z0-9_-]*(\.[a-z0-9_-]+)*$~', $name) === 1 && !str_ends_with($name, '.lock');
    }

    /** @return list<string> codebases, by name */
    public function names(): array
    {
        if (!is_dir($this->repo)) {
            return [];
        }
        $names = array_map(static fn (string $b): string => substr($b, strlen(self::PREFIX)), array_keys(SurfacesBranch::all($this->git, true)));
        sort($names, SORT_STRING);
        return $names;
    }

    /** @return array<string, mixed> */
    public function manifest(string $name): array
    {
        return (array) json_decode($this->git->run('show', 'refs/heads/' . self::PREFIX . "$name:manifest.json"), true, 32, JSON_THROW_ON_ERROR);
    }

    /**
     * Lines that contain every word, in any case, per codebase. Every codebase with a hit is named, with all its hits counted;
     * only the lines shown are limited.
     *
     * @param list<string> $words
     * @param list<string> $files of FILES
     * @param string|null $codebase only codebases whose name contains this
     * @return array{searched: int, total: int, codebases: array<string, array{total: int, lines: list<string>}>}
     */
    public function find(array $words, array $files, ?string $codebase = null, int $limit = 5): array
    {
        $names = array_values(array_filter($this->names(), static fn (string $n): bool => $codebase === null || str_contains($n, strtolower($codebase))));
        $out = [];
        $total = 0;
        $pattern = [];
        foreach ($words as $w) {
            array_push($pattern, ...($pattern === [] ? [] : ['--and']), ...['-e', $w]);
        }
        foreach ($pattern === [] ? [] : array_chunk($names, 200) as $some) {
            $refs = array_map(static fn (string $n): string => 'refs/heads/' . self::PREFIX . $n, $some);
            try {
                $found = $this->git->run('grep', '-z', '-I', '-i', '-F', ...$pattern, ...$refs, ...['--'], ...array_map(static fn (string $f): string => "$f.tsv", $files));
            } catch (GitError $e) {
                if ($e->getCode() === 1) {
                    continue; // no line matches
                }
                throw $e;
            }
            foreach (explode("\n", rtrim($found, "\n")) as $line) {
                [$where, $text] = explode("\0", $line, 2) + [1 => ''];
                $name = substr(explode(':', $where, 2)[0], strlen('refs/heads/' . self::PREFIX));
                $total++;
                $out[$name] ??= ['total' => 0, 'lines' => []];
                if ($out[$name]['total']++ < $limit) {
                    $out[$name]['lines'][] = (string) preg_replace('~ {2,}~', ' ', strtr($text, "\t", ' '));
                }
            }
        }
        ksort($out, SORT_STRING);
        return ['searched' => count($names), 'total' => $total, 'codebases' => $out];
    }
}
