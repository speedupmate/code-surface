<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\Sharing;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\ReleaseHistory;
use CodeSurface\Support\Paths;
use CodeSurface\Support\ReproducibleCommit;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * The sources repos. `sources add --package=<name> --from=<clone or URL>` writes one branch
 * per stable tag, `<prefix>-<tag>` (config/packages.php `sources_branch`), holding `vendor/<package>/` exactly as
 * `git archive <tag>` gives it and a one-package composer.lock with its version and licence. Commits are reproducible
 * (Support\ReproducibleCommit). A clone is only read (`tag --list`, `archive`); a URL is cloned bare into a temp folder
 * and removed afterwards. The sharing guard keeps public packages in `magento-sources`, private ones (of a
 * rule pack) in `magento-sources-private`; local-only packages are refused.
 *
 * The branches of a package form one history (Source\ReleaseHistory): `add` joins them with the dates of the tags.
 * `sources join --repo=<bare repo>` does it for every package of a repo that was written without it.
 */
#[AsCommand(name: 'sources', description: 'The sources repos: `sources add --package=<name> --from=<clone or URL> [--repo=<bare repo>]` adds a branch per stable tag (public packages to magento-sources, private ones to magento-sources-private); `sources join --repo=<bare repo>` joins the releases of each package into one Git history')]
final class SourcesCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'add or join');
        $this->addOption('package', null, InputOption::VALUE_REQUIRED, 'Composer name, e.g. hyva-themes/magento2-theme-module');
        $this->addOption('from', null, InputOption::VALUE_REQUIRED, 'A clone of the package (read only) or its git URL');
        $this->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Bare repo to write (default: setting core_repo, or core_repo_private for private packages)');
        $this->addOption('tags', null, InputOption::VALUE_REQUIRED, 'Only these tags (comma-separated; default: every stable tag)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('action') === 'join') {
            return $this->join($input, $output);
        }
        if ($input->getArgument('action') !== 'add') {
            throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use add or join');
        }
        $rc = RuntimeConfig::fromInput($input);
        $config = PackageConfig::load();
        $package = (string) ($input->getOption('package') ?? throw new \InvalidArgumentException('--package is required'));
        $from = (string) ($input->getOption('from') ?? throw new \InvalidArgumentException('--from is required'));
        $prefix = $config->sourcesBranch($package) ?? throw new \InvalidArgumentException("$package has no sources_branch in config/packages.php");
        $class = Sharing::of($package, $config);
        if (Sharing::repoSuffix($class) === null) {
            throw new \InvalidArgumentException("$package is $class: it goes into no shared repo");
        }
        $repo = rtrim((string) ($input->getOption('repo') ?? ($class === Sharing::PRIVATE ? $rc->coreRepoPrivate : $rc->coreRepo)), '/');
        Sharing::assertAllowed($package, $class, str_ends_with(basename($repo, '.git'), '-private') ? Sharing::PRIVATE : Sharing::PUBLIC);

        $temp = (string) (realpath($rc->tempRoot) ?: $rc->tempRoot) . '/code-surface-sources-' . bin2hex(random_bytes(6));
        mkdir($temp, 0700, true);
        try {
            // a local repo (path or file:// URL) is read in place: `tag --list` and `archive`, through a GitView
            $local = str_starts_with($from, 'file://') ? substr($from, 7) : $from;
            $source = !str_contains($local, '://') && is_dir($local) ? $local : self::bareClone($from, "$temp/remote.git");
            $git = new GitReader($source);
            $only = $input->getOption('tags') === null ? null : array_filter(array_map('trim', explode(',', (string) $input->getOption('tags'))));
            $tags = array_values(array_filter(array_map('trim', explode("\n", $git->run('tag', '--list'))),
                static fn (string $t): bool => preg_match('~^v?\d+(\.\d+){1,3}$~', $t) === 1 && ($only === null || in_array($t, $only, true))));
            $changed = 0;
            foreach ($tags as $tag) {
                $w = "$temp/w";
                Paths::removeDir($w);
                mkdir("$w/vendor/$package", 0700, true);
                $git->run('archive', '--format=tar', '-o', "$temp/t.tar", $tag);
                (new Process(['tar', '-xf', "$temp/t.tar", '-C', "$w/vendor/$package"]))->setTimeout(300)->mustRun();
                unlink("$temp/t.tar");
                $composer = json_decode((string) @file_get_contents("$w/vendor/$package/composer.json"), true);
                $licence = is_array($composer) ? array_values((array) ($composer['license'] ?? [])) : [];
                file_put_contents("$w/composer.lock", json_encode(['packages' => [['license' => $licence, 'name' => $package, 'version' => $tag]]], JSON_UNESCAPED_SLASHES) . "\n");
                $r = ReproducibleCommit::write($repo, "$prefix-$tag", $w, "$prefix-$tag ($package $tag)");
                $changed += (int) $r['changed'];
            }
            if ($tags !== []) {
                ReleaseHistory::join($repo, $prefix, array_intersect_key(ReleaseHistory::tagDates($git), array_flip($tags)));
            }
            $output->writeln(sprintf('%s: %d stable tags into %s (%s), %d branches written, %d unchanged', $package, count($tags), $repo, $class, $changed, count($tags) - $changed));
        } finally {
            Paths::removeDir($temp);
        }
        return Command::SUCCESS;
    }

    /** Only links releases: needs no package configuration, and no rule pack for the packages in the repo. */
    private function join(InputInterface $input, OutputInterface $output): int
    {
        $repo = rtrim((string) ($input->getOption('repo') ?? throw new \InvalidArgumentException('--repo is required')), '/');
        foreach (['package', 'from', 'tags'] as $option) {
            if ($input->getOption($option) !== null) {
                throw new \InvalidArgumentException("--$option is for `sources add`, which joins the package itself");
            }
        }
        foreach (ReleaseHistory::prefixes($repo) as $prefix) {
            $r = ReleaseHistory::join($repo, $prefix);
            $output->writeln(sprintf('%s: %d releases, %d with a date, %d branches changed', $prefix, $r['releases'], $r['dated'], $r['changed']));
        }
        return Command::SUCCESS;
    }

    private static function bareClone(string $url, string $into): string
    {
        $p = new Process(['git', 'clone', '--quiet', '--bare', ...\CodeSurface\Source\GitTransport::options($url, true), '--', $url, $into], null, ['GIT_TERMINAL_PROMPT' => '0']);
        $p->setTimeout(900);
        $p->mustRun();
        return $into;
    }
}
