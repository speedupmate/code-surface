<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\GitError;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\GitView;
use CodeSurface\Support\Paths;
use Symfony\Component\Process\Process;

/**
 * The instance's own hyva-docs clone: `notes sync` clones it into the notes path with the instance's own
 * git access, or fast-forwards it. It only ever writes the notes path, refuses a clone whose origin is not the
 * configured notes URL (setting notes_url; without one, an existing clone is pulled from its own origin), and never touches the shop's clones or the toolset folder.
 */
final class NotesRepository
{
    /**
     * @param list<string> $forbidden folders the notes path must not be inside (clone folders, a toolset copy)
     * @param ?string $own the tool's own folder in a git checkout: allowed, also when it lies in a clone folder (local-packages)
     */
    public function __construct(private readonly string $path, private readonly ?string $url, private readonly array $forbidden = [], private readonly ?int $group = null, private readonly ?string $own = null)
    {
    }

    public static function fromRuntime(RuntimeConfig $rc): self
    {
        if ($rc->docs === null) {
            throw new \RuntimeException('No notes path: no application root or data folder (see `doctor`)');
        }
        $forbidden = [...$rc->clones, ...array_values($rc->clonePaths)];
        if (!$rc->devClone) {
            $forbidden[] = $rc->toolRoot;
        }
        return new self($rc->docs, $rc->notesUrl, $forbidden, $rc->group, $rc->devClone ? $rc->toolRoot : null);
    }

    /** @return array{path: string, state: string, commit: ?string, origin: ?string, url: ?string} */
    public function status(): array
    {
        if (!is_dir($this->path . '/.git')) {
            return ['path' => $this->path, 'state' => 'missing', 'commit' => null, 'origin' => null, 'url' => $this->url];
        }
        return ['path' => $this->path, 'state' => 'present', 'commit' => $this->git('rev-parse', 'HEAD'), 'origin' => $this->origin(), 'url' => $this->url];
    }

    /** @return array{action: string, commit: string} */
    public function sync(): array
    {
        $this->assertAllowedPath();
        if (is_dir($this->path . '/.git')) {
            $origin = $this->origin();
            $url = $this->url ?? $origin;
            if ($url === null || $origin !== $url) {
                throw new \RuntimeException("{$this->path} is a clone of " . ($origin ?? 'nothing') . ', not of ' . ($url ?? 'a remote') . "; refusing to pull. Move it away or set CODE_SURFACE_DOCS.");
            }
            $before = $this->git('rev-parse', 'HEAD');
            $this->pull($url);
            $after = (string) $this->git('rev-parse', 'HEAD');
            return ['action' => $before === $after ? 'up-to-date' : 'pulled', 'commit' => $after];
        }
        if (file_exists($this->path) && (scandir($this->path) ?: []) !== ['.', '..']) {
            throw new \RuntimeException("{$this->path} exists and is not a git clone; refusing to clone into it");
        }
        if ($this->url === null) {
            throw new \RuntimeException('No address for the upgrade notes: set notes_url in the config file, or CODE_SURFACE_NOTES_URL, to a Git repo you can read. The notes are optional.');
        }
        RuntimeConfig::makeSharedDir(dirname($this->path), $this->group);
        $p = new Process(['git', 'clone', '--quiet', ...\CodeSurface\Source\GitTransport::options($this->url, true), '--', $this->url, $this->path], null, self::env());
        $p->setTimeout(900);
        $p->run();
        if (!$p->isSuccessful()) {
            throw new GitError("git clone {$this->url} failed: " . trim($p->getErrorOutput()), $p->getExitCode() ?? 1);
        }
        RuntimeConfig::makeSharedDir($this->path, $this->group);
        return ['action' => 'cloned', 'commit' => (string) $this->git('rev-parse', 'HEAD')];
    }

    private function assertAllowedPath(): void
    {
        if ($this->own !== null && Paths::isInside($this->path, $this->own)) {
            return;
        }
        foreach ($this->forbidden as $dir) {
            $real = realpath($dir) ?: $dir;
            $target = realpath($this->path) ?: $this->path;
            if (Paths::isInside($target, $real)) {
                throw new \RuntimeException("The notes path {$this->path} lies inside $dir (a clone folder or the toolset); refusing to write there");
            }
        }
    }

    private function origin(): ?string
    {
        return $this->git('config', '--get', 'remote.origin.url');
    }

    /** Fast-forwards the checked-out branch from $url, without the clone's own config and hooks (GitView): others may write there. */
    private function pull(string $url): void
    {
        $branch = (string) $this->git('rev-parse', '--symbolic-full-name', 'HEAD');
        if (!str_starts_with($branch, 'refs/heads/')) {
            throw new GitError("git pull failed in {$this->path}: no branch is checked out");
        }
        $view = GitView::of($this->path)->assertWritesStayInside();
        $remote = 'refs/remotes/origin/' . substr($branch, strlen('refs/heads/'));
        $env = $view->env() + ['GIT_WORK_TREE' => (string) realpath($this->path), 'GIT_INDEX_FILE' => $view->gitDir() . '/index'] + self::env();
        foreach ([['fetch', '--quiet', '--no-write-fetch-head', '--no-recurse-submodules', '--no-auto-gc', ...\CodeSurface\Source\GitTransport::options($url), '--', $url, "+$branch:$remote"],
            ['merge', '--ff-only', '--quiet', $remote]] as $args) {
            $p = new Process(['git', ...$args], $this->path, $env);
            $p->setTimeout(900);
            $p->run();
            if (!$p->isSuccessful()) {
                throw new GitError("git pull failed in {$this->path}: " . trim($p->getErrorOutput()), $p->getExitCode() ?? 1);
            }
        }
    }

    private function git(string ...$args): ?string
    {
        $out = (new GitReader($this->path))->tryRun(array_shift($args), ...$args);
        return $out === null ? null : trim($out);
    }

    /** @return array<string, string> */
    private static function env(): array
    {
        $env = ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C'];
        if (getenv('GIT_SSH_COMMAND') === false) {
            $env['GIT_SSH_COMMAND'] = 'ssh -o BatchMode=yes';
        }
        return $env;
    }
}
