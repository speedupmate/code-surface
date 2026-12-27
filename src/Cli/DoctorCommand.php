<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\App\AppContext;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\CloneTags;
use CodeSurface\Source\GitReader;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/** Resolved runtime settings with their origin, plus the checks of `doctor`. */
#[AsCommand(name: 'doctor', description: 'Show the resolved paths (store, reports, notes, clones) and check this instance can run the tool')]
final class DoctorCommand extends Command
{
    public const PHP_FLOOR = '8.4.1';

    protected function configure(): void
    {
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
        $this->addOption('store', null, InputOption::VALUE_REQUIRED, 'Store root');
        $this->addOption('json', null, InputOption::VALUE_NONE, 'Print JSON');
        $this->addOption('network', null, InputOption::VALUE_NONE, 'Also check that public repositories are reachable');
        $this->addOption('offline', null, InputOption::VALUE_NONE, 'Do not ask the clones\' remotes for newer tags (git ls-remote)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        $report = self::report($rc, (bool) $input->getOption('network'), !$input->getOption('offline'), $output->isVerbose());
        if ($rc->coreMirrorFallback && !$input->getOption('offline')) {
            $mirror = new \CodeSurface\Core\MirrorClient($rc->coreMirror, null, 10);
            $ok = $mirror->reachable();
            $report['checks'][] = ['name' => 'core mirror fallback', 'status' => $ok ? 'ok' : 'warn', 'detail' => $rc->coreMirror . ($ok ? ' reachable' : ' not reachable: releases missing from the core repo cannot be checked')];
        }
        if ($input->getOption('json')) {
            $output->writeln((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            foreach ($report['settings'] as $k => $v) {
                if ($k === 'origins') {
                    continue;
                }
                $v = is_bool($v) ? ($v ? 'on' : 'off') : $v;
                $shown = is_array($v) ? ($v === [] ? '—' : implode(', ', array_map(static fn ($a, $b) => is_int($a) ? $b : "$a=$b", array_keys($v), $v))) : ($v ?? '—');
                $origin = $report['settings']['origins'][$k] ?? null;
                $output->writeln(sprintf('%-12s %s%s', $k, $shown, $origin !== null ? "  ($origin)" : ''));
            }
            $output->writeln('');
            foreach ($report['checks'] as $c) {
                $output->writeln(sprintf('%-5s %-22s %s', strtoupper($c['status']), $c['name'], $c['detail']));
            }
            $output->writeln('');
            $output->writeln($report['ok'] ? 'OK' : 'FAILED');
        }
        return $report['ok'] ? Command::SUCCESS : Command::FAILURE;
    }

    /** @return array{settings: array<string, mixed>, checks: list<array{name: string, status: string, detail: string}>, ok: bool} */
    public static function report(RuntimeConfig $rc, bool $network = false, bool $remoteTags = true, bool $verbose = false): array
    {
        $checks = [];
        $add = static function (string $name, string $status, string $detail) use (&$checks): void {
            $checks[] = ['name' => $name, 'status' => $status, 'detail' => $detail];
        };
        $add('php', version_compare(PHP_VERSION, self::PHP_FLOOR, '>=') ? 'ok' : 'fail', PHP_VERSION . ' (needs >= ' . self::PHP_FLOOR . ')');
        $git = new Process(['git', '--version']);
        $git->run();
        $add('git', $git->isSuccessful() ? 'ok' : 'fail', $git->isSuccessful() ? trim($git->getOutput()) : 'git not found');
        $add('app root', $rc->appRoot !== null ? 'ok' : 'fail', $rc->appRoot ?? 'not found: pass --app-root or set CODE_SURFACE_APP_ROOT');
        foreach (['data folder' => $rc->dataDir, 'store' => $rc->storePath(), 'reports' => $rc->checksPath()] as $name => $dir) {
            $add($name, self::writable($dir) ? 'ok' : 'fail', ($dir ?? 'unresolved') . (self::writable($dir) ? (is_dir((string) $dir) ? '' : ' (created on first write)') : ' (not writable)'));
        }
        foreach (self::writerChecks($rc, new \CodeSurface\Runtime\Accounts()) as $c) {
            $add(...$c);
        }
        $tempOk = is_dir($rc->tempRoot) && is_writable($rc->tempRoot) && ($rc->appRoot === null || !Paths::isInside((string) realpath($rc->tempRoot), $rc->appRoot));
        $add('temp', $tempOk ? 'ok' : 'fail', $rc->tempRoot . ($tempOk ? '' : ' (must exist, be writable and lie outside the application root)'));
        if ($rc->docs !== null && is_dir($rc->docs . '/.git')) {
            $commit = (new GitReader($rc->docs))->tryRun('rev-parse', 'HEAD');
            $add('notes', $commit !== null ? 'ok' : 'warn', $rc->docs . ' ' . ($commit !== null ? trim($commit) : '(not readable)'));
        } else {
            $add('notes', $rc->notesUrl === null ? 'ok' : 'warn', ($rc->docs ?? 'unresolved') . ($rc->notesUrl === null ? ' missing (optional; to use them, set notes_url and run `notes sync`); without them' : ' missing: run `notes sync`; until then')
                . ' diffs have no doc links and coverage says unknown instead of covered');
        }
        foreach (Packs::folders() as $id => $folder) {
            $add("rule pack $id", 'ok', $folder);
        }
        foreach (Packs::missing() as $id => $k) {
            $has = array_filter($k['packages'], static fn (string $p): bool => $rc->appRoot !== null && is_dir("{$rc->appRoot}/vendor/$p"));
            $add("rule pack $id", $has === [] ? 'ok' : 'warn', "not installed: {$k['label']} is not checked; everything else is (setting packs)");
        }
        $packages = PackageConfig::load();
        $locator = AppContext::locatorOrNull($rc, $rc->appRoot);
        $surfaces = \CodeSurface\App\DiffServiceFactory::surfaces($rc);
        foreach (\CodeSurface\Package\KnownPackages::all() as $p) {
            try {
                $clone = $locator === null ? throw new \RuntimeException('no clone folders') : $locator->locate($p);
                $s = self::cloneStatus($clone, $remoteTags, $rc->dataDir);
                $add("clone $p", ($s['missing'] !== null && $s['missing'] !== []) || ($s['shallow'] && $s['missing'] === null) ? 'warn' : 'ok', $s['detail']);
            } catch (\RuntimeException) {
                $url = $packages->publicUrl($p);
                $prefix = $packages->sourcesBranch($p);
                $repo = AppContext::sourcesRepos($rc)[\CodeSurface\Package\Sharing::of($p, $packages)] ?? null;
                if ($prefix !== null && $repo !== null && (new \CodeSurface\Source\SourcesRepoSource($repo, $p, $prefix, $rc->tempRoot))->available()) {
                    $add("clone $p", 'ok', "none needed: versions come from $repo");
                    continue;
                }
                if ($surfaces !== null && (new \CodeSurface\Source\SurfacesSource($surfaces, $p))->available()) {
                    $source = new \CodeSurface\Source\SurfacesSource($surfaces, $p);
                    $without = [];
                    foreach (Packs::merge(static fn (Pack $k): array => $k->dataFiles())[$p] ?? [] as $name) {
                        $tags = array_filter($source->tags(), static fn (string $t): bool => $source->file($t, $name) === null);
                        if ($tags !== []) {
                            $without[] = implode(', ', $tags) . " lacks $name";
                        }
                    }
                    $add("clone $p", $without === [] ? 'ok' : 'warn', 'none needed: versions come from the surfaces repos' . ($without === [] ? ''
                        : '; their data for ' . implode('; ', $without) . ', so a class it names as not covered can show as covered: fetch newer data'));
                    continue;
                }
                if ($url === null) {
                    $add("clone $p", 'warn', 'no clone found in ' . (implode(', ', $rc->clones) ?: 'no clone folders') . ', and not in the data repos: clone ' . \CodeSurface\Package\Sharing::surfacesRepo(\CodeSurface\Package\Sharing::of($p, $packages)) . ' (README, Get started), or set clone_paths or CODE_SURFACE_CLONES');
                    continue;
                }
                $status = 'ok';
                $detail = "public $url";
                if ($network) {
                    $p2 = new Process(['git', 'ls-remote', '--exit-code', '--tags', '--', $url], null, ['GIT_TERMINAL_PROMPT' => '0']);
                    $p2->setTimeout(60);
                    $p2->run();
                    [$status, $detail] = $p2->isSuccessful() ? ['ok', "$detail (reachable)"] : ['warn', "$detail (not reachable)"];
                }
                $add("clone $p", $status, $detail);
            }
        }
        foreach ($locator === null ? [] : self::lineChecks($locator, $rc->appRoot) as $c) {
            $add(...$c);
        }
        $add('umask', 'ok', sprintf('%04o', umask()));
        foreach (self::coreRepoChecks($rc) as $c) {
            $add(...$c);
        }
        foreach (self::coreStoreChecks($rc) as $c) {
            $add(...$c);
        }
        foreach (self::surfacesChecks($rc, $verbose) as $c) {
            $add(...$c);
        }
        $limit = (string) ini_get('memory_limit');
        $memory = \CodeSurface\Support\PhpWorker::memoryProblem($limit);
        $add('memory_limit', $memory === null ? 'ok' : 'warn', $memory ?? $limit . ' (parallel build workers inherit it; the largest package, magento/module-catalog, needs about 621 MB)');
        $verification = \CodeSurface\Core\CoreVerificationLog::read($rc->dataDir);
        $differ = array_filter($verification, static fn (array $v): bool => ($v['result'] ?? '') !== 'match');
        if ($verification !== []) {
            // a difference never fails a check: the release's snapshot is used; doctor lists them
            $add('core verification', $differ === [] ? 'ok' : 'warn', $differ === []
                ? count($verification) . ' core snapshots of the installed release match vendor/'
                : (count($verification) - count($differ)) . ' match vendor/; checks use the release\'s code for: ' . implode('; ', array_map(
                    static fn (string $k, array $v): string => $k . ': ' . \CodeSurface\Core\CoreVerificationLog::describe($v), array_keys($differ), $differ)));
        }
        return ['settings' => $rc->describe(), 'checks' => $checks, 'ok' => !in_array('fail', array_column($checks, 'status'), true)];
    }

    /**
     * Whether each configured writer (default: the application root's owner and ai) can write the data folder,
     * store, reports and notes, and whether they carry the shared group with setgid.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function writerChecks(\CodeSurface\Runtime\RuntimeConfig $rc, \CodeSurface\Runtime\Accounts $accounts): array
    {
        $out = [];
        $groupName = $rc->group === null ? null : $accounts->groupName($rc->group);
        $known = array_values(array_filter($rc->writers, $accounts->exists(...)));
        foreach (array_diff($rc->writers, $known) as $missing) {
            $out[] = ["writer $missing", 'warn', 'no such user on this host; not checked'];
        }
        $dirs = array_filter(['data folder' => $rc->dataDir, 'store' => $rc->storePath(), 'reports' => $rc->checksPath(), 'notes' => $rc->docs],
            static fn (?string $d): bool => $d !== null && ($rc->dataDir === null || str_starts_with($d . '/', $rc->dataDir . '/')));
        foreach ($dirs as $name => $dir) {
            if (!is_dir($dir)) {
                if ($name !== 'data folder' || $rc->group === null) {
                    continue;
                }
                $outside = array_values(array_filter($known, static fn (string $u): bool => !in_array($rc->group, $accounts->groupsOf($u), true)));
                $out[] = ["writers $name", $outside === [] ? 'ok' : 'fail', $outside === []
                    ? 'will be created with group ' . $groupName . ' (setgid, g+w); members: ' . implode(', ', $known)
                    : implode(', ', $outside) . " not in group $groupName: add them, or set CODE_SURFACE_GROUP"];
                continue;
            }
            $cannot = array_values(array_filter($known, static fn (string $u): bool => !$accounts->canWrite($u, $dir)));
            $mode = fileperms($dir);
            $problems = [];
            // the shared group and setgid only matter when more than one user writes here
            if (count($known) > 1 && $rc->group !== null && filegroup($dir) !== $rc->group) {
                $problems[] = 'group ' . $accounts->groupName((int) filegroup($dir)) . " instead of $groupName";
            }
            if (count($known) > 1 && ($mode & 02000) === 0) {
                $problems[] = 'no setgid';
            }
            if ($cannot !== []) {
                $problems[] = implode(', ', $cannot) . ' cannot write';
            }
            $out[] = ["writers $name", $cannot !== [] ? 'fail' : ($problems === [] ? 'ok' : 'warn'), $problems === []
                ? 'writable by ' . implode(', ', $known)
                : implode('; ', $problems) . ($groupName !== null ? " (fix: chgrp -R $groupName $dir && chmod -R g+w $dir && find $dir -type d -exec chmod g+s {} +)" : '')];
        }
        if ($rc->dataDir !== null && is_dir($rc->dataDir) && $known !== []) {
            $out[] = self::treeCheck($rc->dataDir, $known, $accounts, $groupName);
        }
        return $out;
    }

    /**
     * Folders and files below the data folder that a writer cannot write: leftovers from before the group
     * fix make reports impossible to rewrite and a `store prune` stop half way. Files inside `.git` and bare `*.git` repos are skipped (git
     * objects are read-only by design); their folders are checked.
     *
     * @param list<string> $writers
     * @return array{0: string, 1: string, 2: string}
     */
    public static function treeCheck(string $dataDir, array $writers, \CodeSurface\Runtime\Accounts $accounts, ?string $groupName): array
    {
        $bad = [];
        $count = 0;
        $config = "$dataDir/config.php";
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dataDir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD);
        foreach ($it as $f) {
            // config.php must not be writable by others: the tool refuses it then (TrustedCode)
            if ($f->isLink() || $f->getPathname() === $config || (!$f->isDir() && str_contains($f->getPathname(), '.git/'))) {
                continue;
            }
            $cannot = array_values(array_filter($writers, static fn (string $u): bool => !$accounts->canWrite($u, $f->getPathname())));
            if ($cannot === []) {
                continue;
            }
            $count++;
            if (count($bad) < 5) {
                $owner = $accounts->userName((int) $f->getOwner()) ?? (string) $f->getOwner();
                $bad[] = sprintf('%s (%s:%s %04o; %s cannot write)', substr($f->getPathname(), strlen($dataDir) + 1), $owner, $accounts->groupName((int) $f->getGroup()), $f->getPerms() & 07777, implode(', ', $cannot));
            }
        }
        if ($count === 0) {
            return ['writers data tree', 'ok', 'every folder and file below the data folder is writable by ' . implode(', ', $writers)];
        }
        return ['writers data tree', 'warn', "$count entries below the data folder are not writable by every writer (reports there cannot be rewritten, `store prune` cannot delete them): "
            . implode('; ', $bad) . ($count > 5 ? '; …' : '') . ($groupName !== null ? " (fix, as the owner or root: chgrp -R $groupName $dataDir && chmod -R g+w $dataDir" . (is_file($config) ? " && chmod go-w $config" : '') . ')' : '')];
    }

    /**
     * A clone's stable release tags against its origin's (`git ls-remote --tags`, nothing fetched; pre-releases
     * ignored): the tags it lacks and, per major.minor line, where its newest tag differs from the remote's. Range
     * starts depend on those line tags. The remote answer is cached in the data folder for check reports.
     *
     * @return array{newest: ?string, missing: list<string>|null, lines: array<string, array{local: ?string, remote: string}>, detail: string, shallow: bool}
     */
    public static function cloneStatus(string $clone, bool $remote = true, ?string $dataDir = null): array
    {
        $git = new GitReader($clone);
        $local = array_values(array_filter(explode("\n", trim((string) $git->tryRun('tag', '--list')))));
        $stable = CloneTags::stable($local);
        $newest = $stable === [] ? null : $stable[count($stable) - 1];
        $detail = $clone . ', newest tag ' . ($newest ?? 'none');
        // A shallow clone has a cut history; its tags (and so its ranges) are often incomplete
        $shallow = trim((string) $git->tryRun('rev-parse', '--is-shallow-repository')) === 'true';
        $missing = null;
        $lines = [];
        if ($remote) {
            $remoteTags = $git->remoteTags();
            if ($remoteTags === null) {
                $detail .= '; remote not reachable (or no origin): missing tags unknown';
            } else {
                CloneTags::remember($dataDir, $clone, $remoteTags);
                ['missing' => $missing, 'lines' => $lines] = CloneTags::compare($local, $remoteTags);
                if ($missing === []) {
                    $detail .= '; has every stable tag of the remote';
                } else {
                    $behind = [];
                    foreach ($lines as $line => $x) {
                        $behind[] = "$line: " . ($x['local'] ?? 'none') . ' < ' . $x['remote'];
                    }
                    $detail .= '; lacks ' . count($missing) . ' stable remote tag' . (count($missing) === 1 ? '' : 's')
                        . ' (lines behind: ' . implode(', ', $behind) . '); ranges start and end at these lines\' newest tags (`clones fetch-tags`)';
                }
            }
        }
        if ($shallow) {
            // Shallow is only a problem when tags are missing (or unknown); with every remote tag it is fine
            $detail .= $missing === [] ? '; shallow clone (history cut), but it has every stable tag of its remote'
                : '; shallow clone: tags and whole lines may be missing (`clones fetch-tags` with the owner\'s OK)';
        }
        return ['newest' => $newest, 'missing' => $missing, 'lines' => $lines, 'detail' => $detail, 'shallow' => $shallow];
    }

    /**
     * The magento-sources repo (default core source): readable, branches, newest release per line, the installed
     * release present; a missing installed release needs the opt-in mirror fallback.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    /**
     * Lines the default ranges need: each line of a deciding package (Pack::lineDeciders()) requires a line of
     * the sibling of a package added by use (e.g. theme-module ^1.3.16, so 1.3); the clones of both should have a tag in
     * it, or checks of extensions for that line skip the added package (and start the sibling elsewhere).
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function lineChecks(\CodeSurface\Source\CloneLocator $locator, ?string $appRoot): array
    {
        $lineOf = static fn (string $t): string => implode('.', array_slice(explode('.', $t), 0, 2));
        $label = '';
        $decider = null;
        foreach (Packs::merge(static fn (Pack $k): array => $k->lineDeciders()) as $p => $label) {
            try {
                $decider = new \CodeSurface\Source\ClonePathSource(new \CodeSurface\Source\LocalCloneSource($appRoot), $locator->locate((string) $p));
                break;
            } catch (\RuntimeException) {
            }
        }
        if ($decider === null) {
            return [];
        }
        $newestPerLine = [];
        foreach (CloneTags::stable($decider->tags()) as $t) {
            $newestPerLine[$lineOf($t)] = $t;
        }
        $out = [];
        foreach (Packs::merge(static fn (Pack $k): array => $k->addedByUse()) as $added) {
            $needed = []; // sibling line => lines of the deciding package that need it
            foreach ($newestPerLine as $line => $tag) {
                $c = json_decode((string) $decider->file($tag, 'composer.json'), true)['require'][$added->lineOf] ?? null;
                $siblingLine = is_string($c) ? \CodeSurface\Version\Constraints::lowestLine($c) : null;
                if ($siblingLine !== null) {
                    $needed[$siblingLine][] = $line;
                }
            }
            ksort($needed, SORT_NATURAL);
            foreach ([$added->lineOf, $added->package] as $p) {
                try {
                    $tags = CloneTags::stable((new \CodeSurface\Source\LocalCloneSource($appRoot))->tags($locator->locate($p)));
                } catch (\RuntimeException) {
                    continue;
                }
                $have = array_values(array_unique(array_map($lineOf, $tags)));
                $lacking = array_diff_key($needed, array_flip($have));
                $out[] = ["default ranges $p", $lacking === [] ? 'ok' : 'warn', $lacking === []
                    ? "has the {$added->lineName}s $label " . implode(', ', array_keys($newestPerLine)) . ' require (' . implode(', ', array_keys($needed)) . ')'
                    : 'lacks ' . implode(', ', array_map(static fn (string $l, array $c): string => "$l.x (needed by $label " . implode(', ', array_map(static fn (string $x): string => "$x.x", $c)) . ')', array_keys($lacking), $lacking))
                        . '; has lines ' . (implode(', ', $have) ?: 'none') . '. Checks of extensions for that line skip the ' . $added->name . ' until `clones fetch-tags` (with the owner\'s OK) adds them'];
            }
        }
        return $out;
    }

    /**
     * The shared core store: present, same generation as this tool, releases, the installed release
     * covered, and a sample of its files against the manifest (`core-store verify` checks every file).
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function coreStoreChecks(RuntimeConfig $rc): array
    {
        if ($rc->coreStore === null) {
            return [['core store', 'ok', 'none attached (core snapshots are built in this instance); set core_store to use a shared one']];
        }
        $manifest = json_decode((string) @file_get_contents($rc->coreStore . '/manifest.json'), true);
        if (!is_array($manifest) || !isset($manifest['files'], $manifest['builder_version'])) {
            return [['core store', 'warn', $rc->coreStore . ': no manifest.json; not used']];
        }
        $gen = \CodeSurface\Build\BuilderVersion::CURRENT;
        if ($manifest['builder_version'] !== $gen) {
            return [['core store', 'warn', "{$rc->coreStore} is generation b{$manifest['builder_version']}, this tool reads b$gen: not used, core snapshots are built in this instance"]];
        }
        $files = array_keys($manifest['files']);
        $bad = [];
        $step = max(1, intdiv(count($files), 25));
        for ($i = 0; $i < count($files); $i += $step) {
            $f = $files[$i];
            if (!is_file("{$rc->coreStore}/$f") || hash_file('sha256', "{$rc->coreStore}/$f") !== $manifest['files'][$f]) {
                $bad[] = $f;
            }
        }
        $installed = $rc->appRoot !== null && is_file($rc->appRoot . '/vendor/composer/installed.json') ? (new \CodeSurface\Core\InstalledCore($rc->appRoot))->productVersion : null;
        $releases = (array) ($manifest['releases'] ?? []);
        $out = [['core store', $bad === [] ? 'ok' : 'fail', $bad === []
            ? sprintf('%s: b%d, %d files, releases %s; a sample of %d files matches the manifest', $rc->coreStore, $gen, count($files), implode(', ', $releases), count(range(0, count($files) - 1, $step)))
            : $rc->coreStore . ': files differ from the manifest: ' . implode(', ', array_slice($bad, 0, 5)) . ' (run core-store verify)']];
        if ($installed !== null) {
            $out[] = ['core store release', in_array($installed, $releases, true) ? 'ok' : 'warn', in_array($installed, $releases, true)
                ? "the installed release $installed is in the shared core store"
                : "the installed release $installed is not in the shared core store: its core snapshots are built in this instance (`warm`)"];
        }
        return $out;
    }

    /**
     * The surfaces repos: each copy with its branches of this generation, branches written by an
     * older differ (their diffs are not used), and where each package of the installed release comes from: the
     * instance store (built here), a surfaces branch, the core store folder, or a local build on first use. Core
     * packages are summed up per origin (listed one by one with -v); Hyvä and Magewire packages always one by one.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function surfacesChecks(RuntimeConfig $rc, bool $verbose = false): array
    {
        $gen = \CodeSurface\Build\BuilderVersion::CURRENT;
        $differ = \CodeSurface\Diff\Differ::VERSION;
        $out = [];
        $catalog = $rc->storePath() === null ? null : \CodeSurface\App\DiffServiceFactory::catalog($rc->storePath(), $rc);
        $layer = $catalog?->surfaces();
        foreach ([$rc->surfacesRepo, $rc->surfacesRepoPrivate] as $repo) {
            if (!is_dir($repo)) {
                $out[] = ['surfaces repo', 'ok', "$repo: not attached" . ($repo === $rc->surfacesRepo ? ' (snapshots and core diffs are built in this instance)' : '')];
                continue;
            }
            $git = new GitReader($repo);
            $all = \CodeSurface\Store\SurfacesBranch::all($git);
            $codebases = count(\CodeSurface\Store\SurfacesBranch::all($git, true));
            $mine = $layer === null ? $all : array_filter($layer->branches(), static fn (array $b): bool => $b['repo'] === $repo);
            $out[] = ['surfaces repo', $mine === [] ? 'warn' : 'ok', sprintf('%s: %d branches of b%d%s', $repo, count($mine), $gen,
                count($all) > count($mine) ? sprintf(', %d of another generation (not used)', count($all) - count($mine)) : '')
                . ($codebases === 0 ? '' : ", $codebases codebases")
                . ($mine === [] ? ': nothing to read; fetch the branches `repos wanted` lists' : '')];
        }
        foreach (array_slice(\CodeSurface\Codebase\CodebaseRepo::paths($rc->surfacesRepoPrivate), 1) as $repo) {
            $out[] = ['surfaces repo', 'ok', sprintf('%s: %d codebases', $repo, count(\CodeSurface\Store\SurfacesBranch::all(new GitReader($repo), true)))];
        }
        // The branches `repos wanted` lists that the instance's copies lack, with the attach step's fetch command
        $missing = [];
        foreach (\CodeSurface\Store\WantedBranches::compute($rc) as $w) {
            if (!ReposCommand::present(\CodeSurface\Store\WantedBranches::copyOf($w['repo'], $rc), $w['branch'])) {
                $missing[$w['repo']][] = $w['branch'];
            }
        }
        foreach ($missing as $repo => $branches) {
            $copy = \CodeSurface\Store\WantedBranches::copyOf($repo, $rc);
            if (!is_dir($copy) && str_starts_with($repo, \CodeSurface\Store\WantedBranches::SOURCES) && $rc->sharedRepos === RuntimeConfig::SHARED_REPOS) {
                continue; // optional: the surfaces repos give versions and data; named only where shared repos are configured
            }
            if (!is_dir($copy) && !$verbose && $rc->sharedRepos === RuntimeConfig::SHARED_REPOS) {
                $out[] = ["wanted $repo", 'warn', "$copy is missing: clone $repo there (README, Get started)"];
                continue;
            }
            $out[] = ["wanted $repo", 'warn', sprintf('%d wanted branch(es) not in %s%s (%s%s); fetch each `repos wanted` line from the shared repos (setting shared_repos), e.g.: %s',
                count($branches), $copy, is_dir($copy) ? '' : ' (no copy yet: git init --bare ' . $copy . ' first)', implode(', ', array_slice($branches, 0, 5)),
                count($branches) > 5 ? ', …' : '', \CodeSurface\Store\WantedBranches::fetchCommand($repo, $branches[0], $rc))
                . ($verbose ? '' : ' (doctor -v prints the command for each)')];
            if ($verbose) {
                foreach ($branches as $b) {
                    $out[] = ["  $repo $b", 'warn', \CodeSurface\Store\WantedBranches::fetchCommand($repo, $b, $rc)];
                }
            }
        }
        foreach ($layer?->branches() ?? [] as $b) {
            if ($b['stale']) {
                $out[] = ['surfaces differ', 'warn', sprintf('%s (%s) was written by differ %d, this tool has differ %d: its diffs are not used (built here); rebuild the branch with `surfaces build`',
                    $b['branch'], substr($b['commit'], 0, 12), $b['differ_version'], $differ)];
            }
        }
        if ($catalog === null || $rc->appRoot === null || !is_file($rc->appRoot . '/vendor/composer/installed.json')) {
            return $out;
        }
        $origin = static function (string $package, string $version) use ($catalog): string {
            $o = $catalog->origin($package, $version);
            return match ($o['layer']) {
                'instance' => 'instance store (built here)',
                'surfaces' => sprintf('surfaces repo %s %s (%s)', basename((string) $o['repo'], '.git'), $o['branch'] ?? '', substr((string) ($o['commit'] ?? ''), 0, 12)),
                'core-store' => 'core store folder',
                default => 'local build on first use',
            };
        };
        $installed = new \CodeSurface\Core\InstalledCore($rc->appRoot);
        $release = $installed->productVersion;
        if ($release !== null) {
            $repo = \CodeSurface\Core\CoreSources::forRuntime($rc, false, false);
            $packages = $repo->has($release) ? $repo->storePackages($release) : [];
            $excluded = [];
            foreach ($layer?->branches() ?? [] as $b) {
                if ($b['set'] === 'magento' && $b['version'] === $release) {
                    $manifest = json_decode((string) (new GitReader($b['repo']))->tryRun('show', $b['commit'] . ':manifest.json'), true);
                    foreach ((array) ($manifest['excluded'] ?? []) as $e) {
                        $excluded[(string) $e['package']] = (string) $e['reason'];
                    }
                }
            }
            $groups = [];
            foreach ($packages as $p) {
                $where = $origin($p, $release);
                if ($where === 'local build on first use' && isset($excluded[$p])) {
                    $where = ($repo->unavailable($release, $p) === null ? $where : 'nowhere, skipped in checks') . " (not shared: {$excluded[$p]})";
                }
                $groups[$where][] = $p;
                if ($verbose) {
                    $out[] = ["  $p", 'ok', "$release: $where"];
                }
            }
            ksort($groups, SORT_STRING);
            $out[] = ['installed core', $packages === [] ? 'warn' : 'ok', $packages === []
                ? "$release: its packages are unknown (in neither the sources nor the surfaces repos)"
                : "$release, " . count($packages) . ' packages: ' . implode('; ', array_map(static fn (string $w, array $ps): string => count($ps) . " from $w"
                    . (count($ps) <= 12 && !str_starts_with($w, 'surfaces repo') ? ' (' . implode(', ', $ps) . ')' : ''), array_keys($groups), $groups))
                    . ($verbose ? '' : ' (doctor -v lists every package)')];
        }
        $data = json_decode((string) file_get_contents($rc->appRoot . '/vendor/composer/installed.json'), true);
        $config = PackageConfig::load();
        foreach ((array) (is_array($data) ? ($data['packages'] ?? $data) : []) as $p) {
            if (is_array($p) && isset($p['name'], $p['version']) && $config->sourcesBranch((string) $p['name']) !== null) {
                $v = (string) $p['version'];
                $out[] = ["installed {$p['name']}", 'ok', "$v: " . $origin((string) $p['name'], $v)];
            }
        }
        return $out;
    }

    public static function coreRepoChecks(RuntimeConfig $rc): array
    {
        $installed = $rc->appRoot !== null && is_file($rc->appRoot . '/vendor/composer/installed.json') ? new \CodeSurface\Core\InstalledCore($rc->appRoot) : null;
        $repo = new \CodeSurface\Core\CoreRepoSource($rc->coreRepo, $installed, sys_get_temp_dir(), null, PackageConfig::load());
        if (!$repo->available()) {
            $all = \CodeSurface\Core\CoreSources::forRuntime($rc, false, false);
            $releases = $all->productVersions();
            if ($releases !== []) {
                $v = $installed?->productVersion;
                $out = [['core repo', 'ok', "{$rc->coreRepo}: not attached (optional); releases come from the surfaces repos: " . implode(', ', $releases)]];
                $out[] = $v !== null && $all->has($v) ? ['core installed', 'ok', "$v ({$installed->distribution}) is in the surfaces repos"]
                    : ['core installed', 'warn', $v === null ? 'installed Magento release unknown (no product-community-edition in vendor/composer/installed.json)'
                        : "$v is not in the surfaces repos: Magento core is not checked by default; magento-sources (docs/reference.md, Package sources) covers more releases"];
                return $out;
            }
            return [['core repo', 'warn', $rc->coreRepo . ' not readable, and no releases in the surfaces repos: core checks need one of them (README, Get started)' . ($rc->coreMirrorFallback ? ' (mirror fallback on)' : '; set CODE_SURFACE_CORE_REPO or enable CODE_SURFACE_CORE_MIRROR_FALLBACK')]];
        }
        $lines = [];
        foreach ($repo->newestPerLine() as $line => $newest) {
            $lines[] = $newest;
        }
        $out = [['core repo', 'ok', $rc->coreRepo . ': ' . count($repo->branches()) . ' releases; newest per line: ' . implode(', ', $lines)]];
        $v = $installed?->productVersion;
        if ($v === null) {
            $out[] = ['core installed', 'warn', 'installed Magento release unknown (no product-community-edition in vendor/composer/installed.json)'];
        } elseif ($repo->has($v)) {
            $out[] = ['core installed', 'ok', "$v ({$installed->distribution}) is in the core repo"];
            if ($installed->edition === 'commerce') {
                // Commerce packages are not in the open-source sources repo and never in a shared store
                $commerce = array_values(array_filter($installed->names(), static fn (string $n): bool => str_starts_with($n, 'magento/') && $repo->lockEntry($v, $n) === null
                    && (str_starts_with($n, 'magento/module-') || str_starts_with($n, 'magento/framework'))));
                sort($commerce, SORT_STRING);
                $out[] = ['core edition', 'ok', "Adobe Commerce $v: core checks cover open-source packages only; " . count($commerce) . ' installed Commerce packages are skipped'
                    . ($commerce === [] ? '' : ' (' . implode(', ', array_slice($commerce, 0, 8)) . (count($commerce) > 8 ? ', …' : '') . ')')];
            }
        } else {
            $out[] = ['core installed', $rc->coreMirrorFallback ? 'ok' : 'warn', "$v is not in the core repo: " . ($rc->coreMirrorFallback ? 'the mirror fallback will download it' : 'enable CODE_SURFACE_CORE_MIRROR_FALLBACK=1 or update the repo')];
        }
        $out[] = ['core fallback', 'ok', $rc->coreMirrorFallback ? "Mage-OS mirror {$rc->coreMirror} on (opt-in)" : 'off (repo only)'];
        return $out;
    }

    private static function writable(?string $dir): bool
    {
        if ($dir === null) {
            return false;
        }
        while (!is_dir($dir)) {
            $parent = dirname($dir);
            if ($parent === $dir) {
                return false;
            }
            $dir = $parent;
        }
        return is_writable($dir);
    }
}
