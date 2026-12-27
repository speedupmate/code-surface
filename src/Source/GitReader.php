<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use Symfony\Component\Process\Process;

/**
 * The only class that runs git against the shop's clones. Read-only subcommands only; anything else
 * throws before a process starts.
 *
 * Every call goes through a GitView: the clone's own config and hooks are never used, because even read-only
 * subcommands run commands named there. It also lets a user other than the clone's owner (the MCP server runs as `ai`,
 * the clones belong to `magento`) read it without changing any git config. Objects a partial clone lacks are not fetched.
 */
final class GitReader
{
    public const ALLOWED = ['archive', 'rev-parse', 'show', 'tag', 'ls-tree', 'cat-file', 'for-each-ref', 'ls-remote', 'config', 'grep'];

    /** @param bool $own a clone this process made itself in its temp folder: opened directly, with its config */
    public function __construct(public readonly string $repository, private readonly bool $own = false)
    {
    }

    public function run(string $subcommand, string ...$args): string
    {
        $this->assertAllowed($subcommand, $args);
        if ($subcommand === 'config' && !$this->own) {
            return GitView::of($this->repository)->config($args[1] ?? '') ?? throw new GitError("git config: no {$args[1]} in {$this->repository}");
        }
        $p = $this->own
            ? new Process(['git', '-c', 'safe.directory=' . (realpath($this->repository) ?: $this->repository), '-C', $this->repository, $subcommand, ...$args], null, ['GIT_TERMINAL_PROMPT' => '0', 'LC_ALL' => 'C', 'GIT_ALLOW_PROTOCOL' => GitView::PROTOCOLS])
            : new Process(['git', $subcommand, ...$args], '/', GitView::of($this->repository)->env());
        $p->setTimeout(300);
        $p->run();
        if (!$p->isSuccessful()) {
            throw new GitError(sprintf('git %s failed in %s: %s', $subcommand, $this->repository, trim($p->getErrorOutput())), $p->getExitCode() ?? 1);
        }
        return $p->getOutput();
    }

    /**
     * Tags of the clone's origin, read with `git ls-remote --tags` (no fetch, nothing written); null when the remote is
     * not reachable within the timeout or the clone has no origin.
     *
     * @return list<string>|null
     */
    public function remoteTags(int $timeout = 15): ?array
    {
        $url = $this->tryRun('config', '--get', 'remote.origin.url');
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        $env = GitView::of($this->repository)->env() + (getenv('GIT_SSH_COMMAND') === false ? ['GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o ConnectTimeout=10'] : []);
        $p = new Process(['git', 'ls-remote', ...GitTransport::options($url), '--tags', '--refs', '--', $url], $this->repository, $env);
        $p->setTimeout($timeout);
        try {
            $p->run();
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            return null;
        }
        if (!$p->isSuccessful()) {
            return null;
        }
        $tags = [];
        foreach (explode("\n", trim($p->getOutput())) as $line) {
            if (preg_match('~\trefs/tags/(.+)$~', $line, $m) === 1) {
                $tags[] = $m[1];
            }
        }
        return $tags;
    }

    /** Like run(), but returns null instead of throwing when git exits non-zero. */
    public function tryRun(string $subcommand, string ...$args): ?string
    {
        try {
            return $this->run($subcommand, ...$args);
        } catch (GitError) {
            return null;
        }
    }

    /** PHP files of a commit that contain the word, below a folder. @return list<string> paths below it */
    public function filesWith(string $ref, string $word, string $folder = ''): array
    {
        $out = [];
        foreach (explode("\n", trim((string) $this->tryRun('grep', '-l', '-I', '-F', '-w', '-e', $word, $ref, '--', $folder === '' ? '*.php' : "$folder/*.php"))) as $line) {
            if (str_starts_with($line, "$ref:" . ($folder === '' ? '' : "$folder/"))) {
                $out[] = substr($line, strlen("$ref:" . ($folder === '' ? '' : "$folder/")));
            }
        }
        return $out;
    }

    /** @param list<string> $args */
    private function assertAllowed(string $subcommand, array $args): void
    {
        if (!in_array($subcommand, self::ALLOWED, true)) {
            throw new \LogicException("git $subcommand is not allowed against a local clone (read-only allow-list)");
        }
        if ($subcommand === 'config' && ($args[0] ?? null) !== '--get') {
            throw new \LogicException('git config is only allowed as config --get');
        }
        if ($subcommand === 'grep' && array_filter($args, static fn (string $a): bool => str_starts_with($a, '-O') || str_starts_with($a, '--open')) !== []) {
            throw new \LogicException('git grep is only allowed for listing');
        }
        if ($subcommand === 'tag') {
            foreach ($args as $a) {
                if (!str_starts_with($a, '-') || in_array($a, ['-d', '--delete', '-a', '-s', '-f', '--force', '-m'], true)) {
                    throw new \LogicException('git tag is only allowed for listing');
                }
            }
        }
    }
}
