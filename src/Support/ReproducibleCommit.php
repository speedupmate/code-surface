<?php

declare(strict_types=1);

namespace CodeSurface\Support;

use Symfony\Component\Process\Process;

/**
 * Writes a folder as the only commit of a branch in a bare repo, reproducibly: an orphan commit
 * with a fixed author and committer (`code-surface <code-surface@localhost>`), fixed dates (2000-01-01T00:00:00
 * +0000), a message that carries no host, user or time, no signing. The same tree and message give the same commit id
 * on any machine. The branch moves only when its tree changes.
 */
final class ReproducibleCommit
{
    public const NAME = 'code-surface';
    public const EMAIL = 'code-surface@localhost';
    public const DATE = '2000-01-01T00:00:00+0000';

    /** @return array{commit: string, changed: bool} */
    public static function write(string $bareRepo, string $branch, string $workTree, string $message): array
    {
        if (!is_dir($bareRepo)) {
            (new Process(['git', 'init', '--quiet', '--bare', $bareRepo]))->mustRun();
        }
        $index = sys_get_temp_dir() . '/code-surface-index-' . bin2hex(random_bytes(6));
        $view = \CodeSurface\Source\GitView::of($bareRepo)->assertWritesStayInside()->env(); // the repo's own config and hooks are not used
        $env = $view + ['GIT_WORK_TREE' => $workTree, 'GIT_INDEX_FILE' => $index,
            'GIT_AUTHOR_NAME' => self::NAME, 'GIT_AUTHOR_EMAIL' => self::EMAIL, 'GIT_AUTHOR_DATE' => self::DATE,
            'GIT_COMMITTER_NAME' => self::NAME, 'GIT_COMMITTER_EMAIL' => self::EMAIL, 'GIT_COMMITTER_DATE' => self::DATE];
        $git = static function (array $args) use ($env, $workTree): string {
            $p = new Process(['git', '-c', 'commit.gpgsign=false', '-c', 'core.autocrlf=false', ...$args], $workTree, $env);
            $p->setTimeout(600);
            return trim($p->mustRun()->getOutput());
        };
        try {
            $git(['add', '--all', '--force', '.']);
            $tree = $git(['write-tree']);
        } finally {
            @unlink($index);
        }
        $current = (new Process(['git', 'rev-parse', '--verify', '--quiet', "refs/heads/$branch^{tree}"], '/', $view))->run() === 0
            ? trim((new Process(['git', 'rev-parse', "refs/heads/$branch^{tree}"], '/', $view))->mustRun()->getOutput()) : null;
        $commit = $git(['commit-tree', $tree, '-m', $message]);
        if ($current === $tree) {
            return ['commit' => trim((new Process(['git', 'rev-parse', "refs/heads/$branch"], '/', $view))->mustRun()->getOutput()), 'changed' => false];
        }
        $git(['update-ref', "refs/heads/$branch", $commit]);
        return ['commit' => $commit, 'changed' => true];
    }
}
