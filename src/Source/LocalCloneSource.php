<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Support\Paths;
use Symfony\Component\Process\Process;

/**
 * Materialises a tag of an existing clone with `git archive` into a temp folder outside the
 * application root. Never checks out, fetches or adds worktrees.
 */
final class LocalCloneSource
{
    private string $tempRoot;

    public function __construct(private readonly ?string $appRoot, ?string $tempRoot = null)
    {
        $root = realpath($tempRoot ?? sys_get_temp_dir());
        if ($root === false) {
            throw new \InvalidArgumentException('Temp root does not exist: ' . ($tempRoot ?? sys_get_temp_dir()));
        }
        if ($appRoot !== null && Paths::isInside($root, realpath($appRoot) ?: $appRoot)) {
            throw new \InvalidArgumentException("Temp root $root is inside the application root $appRoot; refusing to materialise there");
        }
        $this->tempRoot = $root;
    }

    public function materialise(string $clone, string $package, string $version): MaterialisedVersion
    {
        $git = new GitReader($clone);
        $commit = $git->tryRun('rev-parse', '--verify', '--quiet', "refs/tags/$version^{commit}");
        if ($commit === null || trim($commit) === '') {
            throw new \RuntimeException(sprintf(
                'Tag %s not found in %s. Nearest tags: %s',
                $version,
                $clone,
                implode(', ', self::nearest($version, $this->tags($clone))),
            ));
        }
        $commit = trim($commit);
        $treeHash = trim($git->run('rev-parse', '--verify', "$commit^{tree}"));

        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($temp);
        try {
            if (!mkdir($temp . '/tree', 0700, true)) {
                throw new \RuntimeException("Cannot create $temp");
            }
            $tar = $temp . '/archive.tar';
            $git->run('archive', '--format=tar', '-o', $tar, $commit);
            $p = new Process(['tar', '-xf', $tar, '-C', $temp . '/tree']);
            $p->setTimeout(300);
            $p->mustRun();
            unlink($tar);
        } catch (\Throwable $e) {
            Paths::removeDir($temp);
            MaterialisedVersion::untrack($temp);
            throw $e;
        }
        return new MaterialisedVersion($temp, $temp . '/tree', $package, $version, 'git-archive', $commit, $treeHash);
    }

    /** @return list<string> version-sorted tag names */
    public function tags(string $clone): array
    {
        $out = (new GitReader($clone))->run('tag', '--list');
        return VersionSorter::sort(array_values(array_filter(array_map('trim', explode("\n", $out)))));
    }

    /** @param list<string> $tags @return list<string> */
    private static function nearest(string $version, array $tags): array
    {
        $scored = [];
        foreach ($tags as $t) {
            $scored[$t] = levenshtein($version, $t);
        }
        asort($scored);
        return array_slice(array_keys($scored), 0, 5);
    }
}
