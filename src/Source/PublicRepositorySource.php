<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Support\Paths;
use Symfony\Component\Process\Process;

/**
 * A public git repository: one bare, blob-less clone per instance of this class in a temp
 * folder outside the application; versions are archived from it like from a local clone. close() (or process
 * shutdown) removes the clone. No credentials are used.
 */
final class PublicRepositorySource implements VersionSource, CodeSearch
{
    private ?string $bare = null;
    private string $tempRoot;

    public function __construct(public readonly string $url, private readonly ?string $appRoot, ?string $tempRoot = null)
    {
        $this->tempRoot = (string) realpath($tempRoot ?? sys_get_temp_dir());
        if ($appRoot !== null && Paths::isInside($this->tempRoot, realpath($appRoot) ?: $appRoot)) {
            throw new \InvalidArgumentException("Temp root {$this->tempRoot} is inside the application root $appRoot");
        }
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        $bare = $this->bare();
        $git = new GitReader($bare, true);
        $commit = $git->tryRun('rev-parse', '--verify', '--quiet', "refs/tags/$version^{commit}");
        if ($commit === null || trim($commit) === '') {
            throw new \RuntimeException("Tag $version not found in {$this->url}");
        }
        $commit = trim($commit);
        $tree = trim($git->run('rev-parse', '--verify', "$commit^{tree}"));
        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($temp);
        try {
            mkdir($temp . '/tree', 0700, true);
            $git->run('archive', '--format=tar', '-o', $temp . '/archive.tar', $commit);
            (new Process(['tar', '-xf', $temp . '/archive.tar', '-C', $temp . '/tree']))->setTimeout(300)->mustRun();
            unlink($temp . '/archive.tar');
        } catch (\Throwable $e) {
            Paths::removeDir($temp);
            MaterialisedVersion::untrack($temp);
            throw $e;
        }
        return new MaterialisedVersion($temp, $temp . '/tree', $package, $version, 'git-archive-public', $commit, $tree);
    }

    public function file(string $tag, string $path): ?string
    {
        return (new GitReader($this->bare(), true))->tryRun('show', "refs/tags/$tag:$path");
    }

    public function code(string $package, string $version, string $path): ?string
    {
        return $this->file($version, $path);
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        return (new GitReader($this->bare(), true))->filesWith("refs/tags/$version", $word);
    }

    public function tags(): array
    {
        $out = (new GitReader($this->bare(), true))->run('tag', '--list');
        return VersionSorter::sort(array_values(array_filter(array_map('trim', explode("\n", $out)))));
    }

    public function close(): void
    {
        if ($this->bare !== null) {
            Paths::removeDir(dirname($this->bare));
            MaterialisedVersion::untrack(dirname($this->bare));
            $this->bare = null;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    private function bare(): string
    {
        if ($this->bare !== null) {
            return $this->bare;
        }
        $dir = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($dir);
        mkdir($dir, 0700, true);
        $p = new Process(['git', 'clone', '--quiet', '--bare', '--filter=blob:none', ...GitTransport::options($this->url, true), '--', $this->url, $dir . '/repo.git'], null, ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C']);
        $p->setTimeout(600);
        $p->run();
        if (!$p->isSuccessful()) {
            Paths::removeDir($dir);
            MaterialisedVersion::untrack($dir);
            throw new GitError("git clone {$this->url} failed: " . trim($p->getErrorOutput()));
        }
        return $this->bare = $dir . '/repo.git';
    }
}
