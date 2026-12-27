<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Support\Paths;
use Symfony\Component\Process\Process;

/**
 * A package's versions from a sources repo: one orphan branch `<prefix>-<version>` per release,
 * holding `vendor/<package>/` exactly as `git archive <tag>` gave it (so its tree hash is the tag's) and a one-package
 * composer.lock. Read only: `for-each-ref`, `show`, `archive`; the repo may be root-owned (trusted explicitly).
 */
final class SourcesRepoSource implements VersionSource, CodeSearch
{
    private ?array $tags = null;

    public function __construct(
        public readonly string $repo,
        private readonly string $package,
        private readonly string $prefix,
        private readonly string $tempRoot,
    ) {
    }

    /** Whether the repo is readable and has at least one branch of the package. */
    public function available(): bool
    {
        return is_dir($this->repo) && $this->tags() !== [];
    }

    public function tags(): array
    {
        if ($this->tags === null) {
            $out = (string) (new GitReader($this->repo))->tryRun('for-each-ref', '--format=%(refname:short)', "refs/heads/{$this->prefix}-*");
            $tags = [];
            foreach (array_filter(array_map('trim', explode("\n", $out))) as $branch) {
                $v = substr($branch, strlen($this->prefix) + 1);
                if (preg_match('~^v?\d+(\.\d+){1,3}$~', $v) === 1) {
                    $tags[] = $v; // `my-extension-extra-1.0.2` is not a version of prefix `my-extension`
                }
            }
            $this->tags = VersionSorter::sort($tags);
        }
        return $this->tags;
    }

    public function file(string $tag, string $path): ?string
    {
        return (new GitReader($this->repo))->tryRun('show', "refs/heads/{$this->prefix}-$tag:vendor/{$this->package}/$path");
    }

    public function code(string $package, string $version, string $path): ?string
    {
        return $this->file($version, $path);
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        return (new GitReader($this->repo))->filesWith("refs/heads/{$this->prefix}-$version", $word, "vendor/{$this->package}");
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        $git = new GitReader($this->repo);
        $ref = "refs/heads/{$this->prefix}-$version";
        $commit = trim((string) $git->tryRun('rev-parse', '--verify', '--quiet', "$ref^{commit}"));
        if ($commit === '') {
            throw new \RuntimeException("$package $version is not in the sources repo {$this->repo}");
        }
        $tree = trim($git->run('rev-parse', "$commit:vendor/{$this->package}"));
        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($temp);
        try {
            mkdir($temp . '/x', 0700, true);
            $git->run('archive', '--format=tar', '-o', "$temp/p.tar", $commit, "vendor/{$this->package}");
            (new Process(['tar', '-xf', "$temp/p.tar", '-C', "$temp/x"]))->setTimeout(300)->mustRun();
            unlink("$temp/p.tar");
        } catch (\Throwable $e) {
            Paths::removeDir($temp);
            MaterialisedVersion::untrack($temp);
            throw $e;
        }
        return new MaterialisedVersion($temp, "$temp/x/vendor/{$this->package}", $package, $version, 'sources-repo', $commit, $tree, ['branch' => "{$this->prefix}-$version"]);
    }
}
