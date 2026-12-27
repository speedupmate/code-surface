<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Support\ReproducibleCommit;
use Symfony\Component\Process\Process;

/**
 * Joins the release branches of a sources repo (`<prefix>-<version>`) into one history per package, so `git log` works
 * across releases. Each branch gets a new commit with the same tree and message, whose parent is the release it follows
 * (ReleaseOrder). Code is neither copied nor changed. Author, committer and message are fixed, so the same trees and dates
 * give the same commit ids on any machine.
 *
 * The date of a commit is the release date where it is known, else ReproducibleCommit::DATE. A date written once is kept
 * when a later run does not give it. Dates of commits not made by this tool say nothing about the release and are dropped.
 */
final class ReleaseHistory
{
    private const BRANCH = '~^(?<prefix>.+?)-(?<version>v?\d+(?:\.\d+)+(?:-p\d+)?)$~';

    /** @return list<string> the prefixes that have release branches */
    public static function prefixes(string $repo): array
    {
        $prefixes = [];
        foreach (explode("\n", trim((new GitReader($repo))->run('for-each-ref', '--format=%(refname:lstrip=2)', 'refs/heads'))) as $branch) {
            if (preg_match(self::BRANCH, $branch, $m) === 1) {
                $prefixes[$m['prefix']] = true;
            }
        }
        ksort($prefixes);
        return array_map('strval', array_keys($prefixes));
    }

    /**
     * @param array<string, int> $dates version => Unix time of the release
     * @return array{releases: int, changed: int, dated: int}
     */
    public static function join(string $repo, string $prefix, array $dates = []): array
    {
        $unknown = (int) strtotime(ReproducibleCommit::DATE);
        $releases = [];
        $format = '%(refname:lstrip=2)%09%(objectname)%09%(tree)%09%(authorname)%09%(authordate:unix)%09%(contents:subject)';
        foreach (explode("\n", trim((new GitReader($repo))->run('for-each-ref', "--format=$format", 'refs/heads'))) as $line) {
            [$branch, $commit, $tree, $author, $date, $subject] = explode("\t", $line, 6) + array_fill(0, 6, '');
            if (preg_match(self::BRANCH, $branch, $m) !== 1 || $m['prefix'] !== $prefix) {
                continue;
            }
            $releases[$m['version']] = ['branch' => $branch, 'commit' => $commit, 'tree' => $tree, 'subject' => $subject];
            if (!isset($dates[$m['version']]) && $author === ReproducibleCommit::NAME && (int) $date !== $unknown) {
                $dates[$m['version']] = (int) $date;
            }
        }
        $dates = array_intersect_key($dates, $releases);

        $env = GitView::of($repo)->assertWritesStayInside()->env();
        $new = [];
        $updates = '';
        foreach (ReleaseOrder::parents(array_map('strval', array_keys($releases)), $dates) as $version => $parent) {
            $r = $releases[$version];
            $date = ($dates[$version] ?? $unknown) . ' +0000';
            $p = new Process(
                ['git', '-c', 'commit.gpgsign=false', 'commit-tree', $r['tree'], ...($parent === null ? [] : ['-p', $new[$parent]]), '-m', $r['subject']],
                '/',
                $env + ['GIT_AUTHOR_NAME' => ReproducibleCommit::NAME, 'GIT_AUTHOR_EMAIL' => ReproducibleCommit::EMAIL, 'GIT_AUTHOR_DATE' => $date,
                    'GIT_COMMITTER_NAME' => ReproducibleCommit::NAME, 'GIT_COMMITTER_EMAIL' => ReproducibleCommit::EMAIL, 'GIT_COMMITTER_DATE' => $date],
            );
            $new[$version] = trim($p->mustRun()->getOutput());
            if ($new[$version] !== $r['commit']) {
                $updates .= "update refs/heads/{$r['branch']} {$new[$version]} {$r['commit']}\n";
            }
        }
        if ($updates !== '') {
            // one transaction: all branches move, or none
            (new Process(['git', 'update-ref', '--stdin'], '/', $env, $updates))->mustRun();
        }
        return ['releases' => count($releases), 'changed' => substr_count($updates, "\n"), 'dated' => count($dates)];
    }

    /** @return array<string, int> tag => Unix time of the release */
    public static function tagDates(GitReader $git): array
    {
        $dates = [];
        foreach (explode("\n", trim($git->run('for-each-ref', '--format=%(refname:lstrip=2)%09%(creatordate:unix)', 'refs/tags'))) as $line) {
            [$tag, $date] = explode("\t", $line) + ['', ''];
            if ($date !== '') {
                $dates[$tag] = (int) $date;
            }
        }
        return $dates;
    }
}
