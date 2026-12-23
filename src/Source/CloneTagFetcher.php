<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use Symfony\Component\Process\Process;

/**
 * The one write the tool ever does to a shop clone, and only on request (`clones fetch-tags`): fetch the origin's
 * tags into refs/tags with the instance's own git access. Nothing else moves: no checkout, no branch or
 * remote-tracking ref, no FETCH_HEAD, existing tags are never overwritten. HEAD and all branch refs are compared
 * before and after; any difference is reported as an error.
 */
final class CloneTagFetcher
{
    /** @return array{new: list<string>, newest: ?string} tags that were added, and the newest stable tag afterwards */
    public function fetch(string $clone): array
    {
        $git = new GitReader($clone);
        $before = $this->state($git);
        $tagsBefore = $this->tags($git);
        $view = GitView::of($clone)->assertWritesStayInside();
        $env = $view->env() + (getenv('GIT_SSH_COMMAND') === false ? ['GIT_SSH_COMMAND' => 'ssh -o BatchMode=yes -o ConnectTimeout=10'] : []);
        $origin = trim((string) $git->tryRun('config', '--get', 'remote.origin.url'));
        if ($origin === '') {
            throw new GitError("$clone has no origin to fetch from");
        }
        // the clone's setting for files several users write; nothing else of its config is used (GitView)
        $shared = (string) $view->config('core.sharedrepository');
        $p = new Process(['git', ...(preg_match('~^(group|true|all|world|everybody|[012]|0[0-7]{3})$~', $shared) === 1 ? ['-c', "core.sharedRepository=$shared"] : []), 'fetch', '--quiet', '--no-write-fetch-head', '--no-recurse-submodules', '--no-auto-gc',
            ...GitTransport::options($origin), '--', $origin, 'refs/tags/*:refs/tags/*'], $clone, $env);
        $p->setTimeout(600);
        $p->run();
        $after = $this->state($git);
        if ($after !== $before) {
            throw new \RuntimeException("HEAD or branch refs of $clone changed during the tag fetch; check the clone");
        }
        if (!$p->isSuccessful()) {
            throw new GitError("git fetch of tags failed in $clone: " . trim($p->getErrorOutput()), $p->getExitCode() ?? 1);
        }
        $tagsAfter = $this->tags($git);
        $new = array_values(array_diff($tagsAfter, $tagsBefore));
        $stable = \CodeSurface\Version\VersionOrder::sort(array_values(array_filter($tagsAfter, \CodeSurface\Version\VersionOrder::isStable(...))));
        return ['new' => \CodeSurface\Version\VersionOrder::sort($new), 'newest' => $stable === [] ? null : $stable[count($stable) - 1]];
    }

    /** HEAD (commit and symbolic ref) plus every branch and remote-tracking ref. */
    private function state(GitReader $git): string
    {
        return trim((string) $git->tryRun('rev-parse', 'HEAD')) . "\n" . trim((string) $git->tryRun('rev-parse', '--symbolic-full-name', 'HEAD'))
            . "\n" . trim((string) $git->tryRun('for-each-ref', '--format=%(refname) %(objectname)', 'refs/heads', 'refs/remotes'));
    }

    /** @return list<string> */
    private function tags(GitReader $git): array
    {
        return array_values(array_filter(explode("\n", trim((string) $git->tryRun('tag', '--list')))));
    }
}
