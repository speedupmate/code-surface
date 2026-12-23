<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Core\CorePackages;
use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreRepoSource;
use CodeSurface\Core\Distribution;
use CodeSurface\Core\Distributions;
use CodeSurface\Diff\Differ;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\Sharing;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use CodeSurface\Support\ReproducibleCommit;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * The surfaces repos. `surfaces build --set=<set> --versions=…` builds the compact store files of
 * each version in a temp store (build-diff children with --shared-build: no instance store, no clone, sources repos
 * only) and commits one orphan branch per version, `surface/<set>-<version>` (Store\SurfacesBranch), reproducibly (Support\ReproducibleCommit):
 *
 *     <vendor>/<package>/<version>/surface.json             every package of the version
 *     <vendor>/<package>/diffs/<from>..<version>/diff.json   Magento only: the diffs that end at this version
 *     <vendor>/<package>/<version>/<file>                    the data files a rule pack names for the package
 *     manifest.json                                          generation, versions, packages with class and licence,
 *                                                            excluded packages with reasons, sha256 per file
 *
 * Sets: `magento` (every open-source store package of a release; proprietary and unlicensed ones are left out and
 * listed), and one per non-core package, named by its `sources_branch` (hyva-theme-module, hyva-default-theme,
 * magewire, ..., see Pack::packages()). Non-core branches hold snapshots only:
 * their diffs carry this instance's Hyvä notes (doc links) and coverage, so instances compute them. No markdown.
 * The repo's class comes from its name (`-private`); a package of another class is refused.
 */
#[AsCommand(name: 'surfaces', description: 'The surfaces repos: `surfaces build --set=<magento|hyva-theme-module|…> --versions=… [--repo=<bare repo>]` commits one branch per version with compact snapshots (and Magento diffs) and a manifest')]
final class SurfacesCommand extends Command
{
    public const SET_MAGENTO = 'magento';

    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'build');
        $this->addOption('set', null, InputOption::VALUE_REQUIRED, 'magento, or a non-core package by its sources_branch (hyva-theme-module, magewire, ..., or one of a rule pack)');
        $this->addOption('versions', null, InputOption::VALUE_REQUIRED, 'Comma-separated releases or tags, e.g. 2.4.8-p5,2.4.9 or 1.5.7; `all`: every sources branch of a package set');
        $this->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Bare repo to write (default: setting surfaces_repo, or surfaces_repo_private for private sets)');
        $this->addOption('replace', null, InputOption::VALUE_NONE, 'Rewrite branches even when they lose diffs they have (default: such branches are skipped)');
        $this->addOption('jobs', null, InputOption::VALUE_REQUIRED, 'Parallel builds (default: setting core_store_jobs, 8)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('action') !== 'build') {
            throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use build');
        }
        $rc = RuntimeConfig::fromInput($input);
        $config = PackageConfig::load();
        $set = (string) ($input->getOption('set') ?? throw new \InvalidArgumentException('--set is required'));
        $versions = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $input->getOption('versions'))))));
        if ($versions === []) {
            throw new \InvalidArgumentException('--versions is required');
        }
        CoreStoreCommand::assertWorkerMemory();
        $start = microtime(true);
        $temp = (string) (realpath($rc->tempRoot) ?: $rc->tempRoot) . '/code-surface-surfaces-' . bin2hex(random_bytes(6));
        mkdir($temp, 0700, true);
        try {
            $class = self::setClass($config, $set);
            $repo = rtrim((string) ($input->getOption('repo') ?? ($class === Sharing::PRIVATE ? $rc->surfacesRepoPrivate : $rc->surfacesRepo)), '/');
            $repoClass = str_ends_with(basename($repo, '.git'), '-private') ? Sharing::PRIVATE : Sharing::PUBLIC;
            $distribution = Distributions::byId($set);
            if ($set !== self::SET_MAGENTO && $distribution === null) {
                Sharing::assertAllowed((string) $config->packageForSourcesBranch($set), $class, $repoClass);
            }
            $plan = match (true) {
                $set === self::SET_MAGENTO => $this->magentoPlan($rc, $config, $versions),
                $distribution !== null => $this->distributionPlan($distribution, $rc, $config, $versions, $repo),
                default => self::packagePlan($rc, $config, $set, $versions),
            };
            foreach ($plan['packages'] as $byPackage) {
                foreach ($byPackage as $p => $info) {
                    Sharing::assertAllowed($p, $info['class'], $repoClass);
                }
            }
            $store = "$temp/store";
            mkdir($store, 0700, true);
            // base releases of cross-distribution diffs take part in pairs only: no branch, no snapshot job of their own
            $jobs = array_values(array_filter(CoreStoreCommand::jobs($plan['pairs'], array_map('array_keys', $plan['packages'] + ($plan['bases'] ?? []))),
                static fn (array $j): bool => $j[2] !== null || isset($plan['packages'][$j[1]])));
            $n = max(1, (int) ($input->getOption('jobs') ?? $rc->coreStoreJobs));
            $output->writeln(sprintf('%s: building %d jobs (%d diffs) for %s with %d processes', $set, count($jobs), count(array_filter($jobs, static fn (array $j): bool => $j[2] !== null)), implode(', ', $plan['versions']), $n));
            $failed = CoreStoreCommand::runJobs($jobs, $n, $store, $rc->appRoot);
            $failedAt = [];
            foreach ($failed as $f) {
                foreach (explode('..', $f['job']) as $v) {
                    $failedAt[$v][] = "{$f['package']} {$f['job']}: {$f['error']}";
                }
            }
            $gen = BuilderVersion::CURRENT;
            $dataFiles = Packs::merge(static fn (Pack $p): array => $p->dataFiles());
            $written = 0;
            foreach ($plan['versions'] as $v) {
                if (isset($failedAt[$v])) {
                    $output->writeln(sprintf('<error>%s not written: %d build(s) failed</error> (%s)', self::branch($set, $v), count($failedAt[$v]), implode('; ', array_slice($failedAt[$v], 0, 3))));
                    continue;
                }
                $w = "$temp/w";
                Paths::removeDir($w);
                mkdir($w, 0700, true);
                $diffs = [];
                foreach (array_keys($plan['packages'][$v]) as $p) {
                    self::copy("$store/b$gen/$p/$v/surface.json", "$w/$p/$v/surface.json");
                    foreach ($dataFiles[$p] ?? [] as $name) {
                        $source = new \CodeSurface\Source\SourcesRepoSource($class === Sharing::PRIVATE ? $rc->coreRepoPrivate : $rc->coreRepo, $p, $set, $temp);
                        file_put_contents("$w/$p/$v/$name", $source->file($v, $name) ?? throw new \RuntimeException("$p $v has no $name"));
                    }
                    foreach ($plan['pairs'] as [$f, $t]) {
                        if ($t === $v && (isset($plan['packages'][$f][$p]) || isset($plan['bases'][$f][$p])) && $plan['diffs']) {
                            self::copy("$store/b$gen/$p/diffs/$f..$v/diff.json", "$w/$p/diffs/$f..$v/diff.json");
                            $diffs["$f..$v"] = true;
                        }
                    }
                }
                $branch = self::branch($set, $v);
                // a branch's diffs depend on the releases built with it: a run without them must not drop them
                $had = json_decode((string) (new \CodeSurface\Source\GitReader($repo))->tryRun('show', "refs/heads/$branch:manifest.json"), true);
                $lost = is_dir($repo) && is_array($had) ? array_values(array_diff((array) ($had['diffs'] ?? []), array_keys($diffs))) : [];
                if ($lost !== [] && !$input->getOption('replace')) {
                    $output->writeln(sprintf('<comment>skipped   %s: it has %s, which this run does not build (add their releases to --versions, or pass --replace)</comment>', $branch, implode(', ', $lost)));
                    continue;
                }
                file_put_contents("$w/manifest.json", self::json(self::manifest($w, $set, $v, $plan, array_keys($diffs))));
                $r = ReproducibleCommit::write($repo, $branch, $w, "$branch ($set $v; generation b$gen)");
                $written += (int) $r['changed'];
                $output->writeln(sprintf('%s %s: %d packages, %d diffs, %d excluded, commit %s', $r['changed'] ? 'wrote    ' : 'unchanged', $branch,
                    count($plan['packages'][$v]), count($diffs), count($plan['excluded'][$v] ?? []), substr($r['commit'], 0, 12)));
            }
            $output->writeln(sprintf('Done in %.1f s: %d of %d branches written into %s (%s); %d build(s) failed.', microtime(true) - $start, $written, count($plan['versions']), $repo, $repoClass, count($failed)));
            return $failed === [] ? Command::SUCCESS : Command::FAILURE;
        } finally {
            Paths::removeDir($temp);
        }
    }

    /**
     * A distribution's releases from the sources repo's `<id>-*` branches: every store package under its magento/*
     * name (Core\DistributionMap; additions are listed, not built), the same licence rule as Magento. Diffs: from
     * the previous release of this run, and from the Magento release it is based on when that release has a
     * branch in the surfaces repo being written (so `compare` finds it next to the Magento snapshots).
     *
     * @param list<string> $versions `4.2.0`, `<id>-4.2.0` or `all`
     * @return array<string, mixed>
     */
    private function distributionPlan(Distribution $d, RuntimeConfig $rc, PackageConfig $config, array $versions, string $surfacesRepo): array
    {
        $repo = new CoreRepoSource($rc->coreRepo, null, (string) (realpath($rc->tempRoot) ?: $rc->tempRoot), null, $config);
        if (!$repo->available()) {
            throw new \RuntimeException("The magento-sources repo is not readable: {$rc->coreRepo}");
        }
        if ($versions === ['all']) {
            $versions = array_values(array_filter($repo->productVersions(), static fn (string $r): bool => Distributions::idOf($r) === $d->id()));
        }
        $versions = array_map(static fn (string $v): string => Distributions::idOf($v) === $d->id() ? $v : $d->id() . "-$v", $versions);
        foreach ($versions as $v) {
            if (!$repo->has($v)) {
                throw new \InvalidArgumentException("$v is not a {$d->label()} release in the sources repo");
            }
        }
        usort($versions, CoreRangeResolver::compare(...));
        $surfaces = is_dir($surfacesRepo) ? new \CodeSurface\Source\GitReader($surfacesRepo) : null;
        $packages = $excluded = $sources = $maps = $bases = $pairs = [];
        $previous = null;
        foreach ($versions as $v) {
            $map = $repo->distributionMap($v) ?? throw new \RuntimeException("No map for $v");
            $maps[$v] = $map->toArray();
            [$packages[$v], $excluded[$v]] = self::releasePackages($repo, $config, $v);
            foreach ($map->additions as $a) {
                $excluded[$v][] = ['package' => $a, 'reason' => $d->label() . \CodeSurface\Core\SurfacesReleases::ADDITION];
            }
            $sources[$v] = ['branch' => $v, 'commit' => $repo->commit($v), 'repo' => 'magento-sources'];
            if ($previous !== null) {
                $pairs[] = [$previous, $v];
            }
            $previous = $v;
            $base = $map->baseRelease;
            if ($base !== null && $repo->has($base) && $surfaces?->tryRun('rev-parse', '--verify', '--quiet', 'refs/heads/' . \CodeSurface\Store\SurfacesBranch::name("magento-$base") . '^{commit}') !== null) {
                $bases[$base] ??= self::releasePackages($repo, $config, $base)[0];
                $pairs[] = [$base, $v];
            }
        }
        return ['class' => Sharing::PUBLIC, 'versions' => $versions, 'packages' => $packages, 'excluded' => $excluded, 'pairs' => $pairs, 'diffs' => true,
            'sources' => $sources, 'maps' => $maps, 'bases' => $bases];
    }

    /**
     * The public store packages of a release and the ones left out for their licence.
     *
     * @return array{0: array<string, array{class: string, licence: list<string>}>, 1: list<array{package: string, reason: string}>}
     */
    private static function releasePackages(CoreRepoSource $repo, PackageConfig $config, string $release): array
    {
        $packages = $excluded = [];
        foreach ($repo->storePackages($release) as $p) {
            $composer = CorePackages::composerName($p);
            $entry = $repo->lockEntry($release, $composer);
            $class = Sharing::of($composer, $config, $entry);
            $licence = array_values(array_map('strval', (array) ($entry['license'] ?? [])));
            if ($class !== Sharing::PUBLIC) {
                $excluded[] = ['package' => $p, 'reason' => 'licence ' . ($licence === [] ? 'none' : implode(', ', $licence)) . ": $class"];
                continue;
            }
            $packages[$p] = ['class' => $class, 'licence' => $licence];
        }
        return [$packages, $excluded];
    }

    /** A distribution's version carries its set (`mageos-4.2.0`). */
    private static function branch(string $set, string $version): string
    {
        return \CodeSurface\Store\SurfacesBranch::name(Distributions::byId($set) !== null ? $version : "$set-$version");
    }

    /** The sharing class of a set: Magento is public (its local-only packages are left out), a package set its package's. */
    private static function setClass(PackageConfig $config, string $set): string
    {
        if ($set === self::SET_MAGENTO || Distributions::byId($set) !== null) {
            return Sharing::PUBLIC;
        }
        $package = $config->packageForSourcesBranch($set)
            ?? throw new \InvalidArgumentException("Unknown set $set: use magento or a sources_branch of config/packages.php");
        $class = Sharing::of($package, $config);
        if (Sharing::repoSuffix($class) === null) {
            throw new \InvalidArgumentException("$package is $class: it goes into no shared repo");
        }
        return $class;
    }

    /**
     * Magento releases from the sources repo: every store package, its class and licence from the release lock; the
     * diffs between consecutive releases and of each release's default core range (as `core-store build`).
     *
     * @param list<string> $versions
     * @return array{class: string, versions: list<string>, packages: array<string, array<string, array{class: string, licence: list<string>}>>, excluded: array<string, list<array{package: string, reason: string}>>, pairs: list<array{0: string, 1: string}>, diffs: bool, sources: array<string, array<string, string>>, maps?: array<string, array<string, mixed>>, bases?: array<string, array<string, array{class: string, licence: list<string>}>>}
     */
    private function magentoPlan(RuntimeConfig $rc, PackageConfig $config, array $versions): array
    {
        $repo = new CoreRepoSource($rc->coreRepo, null, (string) (realpath($rc->tempRoot) ?: $rc->tempRoot), null, $config);
        if (!$repo->available()) {
            throw new \RuntimeException("The magento-sources repo is not readable: {$rc->coreRepo}");
        }
        foreach ($versions as $v) {
            $d = Distributions::of($v);
            if ($d !== null || !$repo->has($v)) {
                throw new \InvalidArgumentException("$v is not a Magento release in the sources repo" . ($d === null ? '' : " ({$d->label()}: --set={$d->id()})"));
            }
        }
        usort($versions, CoreRangeResolver::compare(...));
        $packages = $excluded = $sources = [];
        foreach ($versions as $v) {
            $packages[$v] = [];
            foreach ($repo->storePackages($v) as $p) {
                $composer = CorePackages::composerName($p);
                $entry = $repo->lockEntry($v, $composer);
                $class = Sharing::of($composer, $config, $entry);
                $licence = array_values(array_map('strval', (array) ($entry['license'] ?? [])));
                if ($class !== Sharing::PUBLIC) {
                    $excluded[$v][] = ['package' => $p, 'reason' => 'licence ' . ($licence === [] ? 'none' : implode(', ', $licence)) . ": $class"];
                    continue;
                }
                $packages[$v][$p] = ['class' => $class, 'licence' => $licence];
            }
            $sources[$v] = ['branch' => 'magento-' . $v, 'commit' => $repo->commit($v), 'repo' => 'magento-sources'];
        }
        return ['class' => Sharing::PUBLIC, 'versions' => $versions, 'packages' => $packages, 'excluded' => $excluded, 'pairs' => CoreStoreCommand::pairs($repo, $versions), 'diffs' => true, 'sources' => $sources];
    }

    /**
     * One non-core package, named by its sources_branch: snapshots only (no pairs); licence and commit from the
     * package's sources branches (`sources add`).
     *
     * @param list<string> $versions
     * @return array{class: string, versions: list<string>, packages: array<string, array<string, array{class: string, licence: list<string>}>>, excluded: array<string, list<array{package: string, reason: string}>>, pairs: list<array{0: string, 1: string}>, diffs: bool, sources: array<string, array<string, string>>, maps?: array<string, array<string, mixed>>, bases?: array<string, array<string, array{class: string, licence: list<string>}>>}
     */
    private static function packagePlan(RuntimeConfig $rc, PackageConfig $config, string $set, array $versions): array
    {
        $package = (string) $config->packageForSourcesBranch($set);
        $class = self::setClass($config, $set);
        $sourcesRepo = $class === Sharing::PRIVATE ? $rc->coreRepoPrivate : $rc->coreRepo;
        $git = new \CodeSurface\Source\GitReader($sourcesRepo);
        if ($versions === ['all']) {
            // every stable version of the package in the sources repo (the host step)
            $versions = [];
            foreach (array_filter(explode("\n", (string) $git->tryRun('for-each-ref', '--format=%(refname:short)', "refs/heads/$set-*"))) as $b) {
                if (preg_match('~^v?\d+(\.\d+){1,3}$~', $v = substr($b, strlen($set) + 1)) === 1) {
                    $versions[] = $v;
                }
            }
            if ($versions === []) {
                throw new \InvalidArgumentException("No $set-* branches in $sourcesRepo (add them with `sources add --package=$package`)");
            }
        }
        usort($versions, \CodeSurface\Version\VersionOrder::compare(...));
        $packages = $sources = [];
        foreach ($versions as $v) {
            $lock = json_decode((string) $git->tryRun('show', "refs/heads/$set-$v:composer.lock"), true)
                ?? throw new \InvalidArgumentException("$set-$v is not a branch of $sourcesRepo (add it with `sources add --package=$package`)");
            $packages[$v] = [$package => ['class' => $class, 'licence' => array_values(array_map('strval', (array) ($lock['packages'][0]['license'] ?? [])))]];
            $sources[$v] = ['branch' => "$set-$v", 'commit' => trim($git->run('rev-parse', "refs/heads/$set-$v^{commit}")), 'repo' => 'magento-sources' . Sharing::repoSuffix($class)];
        }
        return ['class' => $class, 'versions' => $versions, 'packages' => $packages, 'excluded' => [], 'pairs' => [], 'diffs' => false, 'sources' => $sources];
    }

    /**
     * @param array{class: string, versions: list<string>, packages: array<string, array<string, array{class: string, licence: list<string>}>>, excluded: array<string, list<array{package: string, reason: string}>>, pairs: list<array{0: string, 1: string}>, diffs: bool, sources: array<string, array<string, string>>, maps?: array<string, array<string, mixed>>, bases?: array<string, array<string, array{class: string, licence: list<string>}>>} $plan
     * @param list<string> $diffs
     * @return array<string, mixed>
     */
    private static function manifest(string $w, string $set, string $v, array $plan, array $diffs): array
    {
        $files = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($w, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($w) + 1);
            if ($f->isFile() && $rel !== 'manifest.json') {
                $files[$rel] = hash_file('sha256', $f->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        $packages = $plan['packages'][$v];
        ksort($packages, SORT_STRING);
        sort($diffs, SORT_STRING);
        // no tool version and no timestamps: a branch moves only when its bytes change
        return [
            'builder_version' => BuilderVersion::CURRENT,
            'builder_versions' => BuilderVersion::map()[BuilderVersion::CURRENT],
            'class' => $plan['class'],
            'diffs' => $diffs,
            'differ_version' => Differ::VERSION,
            'excluded' => $plan['excluded'][$v] ?? [],
            'files' => $files,
            'kind' => 'code-surface surfaces',
            'packages' => $packages,
            'set' => $set,
            'source' => $plan['sources'][$v],
            'version' => $v,
        ] + (isset($plan['maps'][$v]) ? ['distribution' => $plan['maps'][$v]] : []); // distributions only: other manifests keep their bytes
    }

    private static function copy(string $from, string $to): void
    {
        if (!is_file($from)) {
            throw new \RuntimeException("Missing build output: $from");
        }
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0700, true);
        }
        copy($from, $to);
    }

    /** @param array<string, mixed> $data compact, sorted keys at every level (as the store files) */
    private static function json(array $data): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (is_array($v) && !array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return is_array($v) ? array_map($sort, $v) : $v;
        };
        return json_encode($sort($data), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
