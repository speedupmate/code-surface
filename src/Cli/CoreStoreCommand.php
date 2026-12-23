<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreRepoSource;
use CodeSurface\Core\CorePackages;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * The shared read-only core store. `core-store build` builds every package of the given releases
 * from the magento-sources repo, independent of this instance (no installed release, no vendor/ verification, no
 * notes): the diffs between consecutive releases and those the default core ranges need, and a snapshot for packages
 * outside any diff. It writes `manifest.json` (generation, builder versions, release commits, sha256 per file; no
 * timestamps, so two builds of the same input are identical). `core-store verify` checks a store against its manifest.
 */
#[AsCommand(name: 'core-store', description: 'The shared core store: `core-store build --releases=… --out=<dir>` builds it from the magento-sources repo; `core-store verify --out=<dir>` checks it against its manifest')]
final class CoreStoreCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'build, verify or check-memory');
        $this->addOption('out', null, InputOption::VALUE_REQUIRED, 'Store root of the shared core store (b<N>/ and manifest.json inside)');
        $this->addOption('releases', null, InputOption::VALUE_REQUIRED, 'build: comma-separated Magento releases, e.g. 2.4.9,2.4.8-p5');
        $this->addOption('packages', null, InputOption::VALUE_REQUIRED, 'build: only these packages (comma-separated; default every package of each release)');
        $this->addOption('jobs', null, InputOption::VALUE_REQUIRED, 'build: parallel builds (default: setting core_store_jobs, 8)');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getArgument('action') === 'check-memory') {
            return self::checkMemory($output);
        }
        $out = rtrim((string) ($input->getOption('out') ?? throw new \InvalidArgumentException('--out is required')), '/');
        return match ($input->getArgument('action')) {
            'build' => $this->build($input, $output, $out),
            'verify' => self::verify($output, $out),
            default => throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use build or verify'),
        };
    }

    /** The host scripts' first step: fails when build workers would start with too little memory. */
    public static function checkMemory(OutputInterface $output): int
    {
        $problem = \CodeSurface\Support\PhpWorker::memoryProblem();
        $output->writeln($problem === null
            ? sprintf('memory_limit %s: build workers inherit it; enough (at least %dM)', ini_get('memory_limit'), \CodeSurface\Support\PhpWorker::MEMORY_FLOOR_MB)
            : "<error>$problem</error>");
        return $problem === null ? Command::SUCCESS : Command::FAILURE;
    }

    /** Before any build: workers with too little memory would fail every large package one by one. */
    public static function assertWorkerMemory(): void
    {
        if (($problem = \CodeSurface\Support\PhpWorker::memoryProblem()) !== null) {
            throw new \RuntimeException($problem);
        }
    }

    private function build(InputInterface $input, OutputInterface $output, string $out): int
    {
        self::assertWorkerMemory();
        $rc = RuntimeConfig::fromInput($input);
        $start = microtime(true);
        $repo = new CoreRepoSource($rc->coreRepo, null, (string) (realpath($rc->tempRoot) ?: $rc->tempRoot), null, PackageConfig::load());
        if (!$repo->available()) {
            throw new \RuntimeException("The magento-sources repo is not readable: {$rc->coreRepo}");
        }
        $releases = array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $input->getOption('releases'))))));
        foreach ($releases as $r) {
            if (\CodeSurface\Core\Distributions::of($r) !== null || !$repo->has($r)) {
                throw new \InvalidArgumentException("$r is not a Magento release in the core repo");
            }
        }
        if ($releases === []) {
            throw new \InvalidArgumentException('--releases is required');
        }
        usort($releases, CoreRangeResolver::compare(...));
        $packages = [];
        foreach ($releases as $r) {
            $packages[$r] = $repo->storePackages($r);
        }
        if (($only = $input->getOption('packages')) !== null) {
            $only = array_values(array_filter(array_map('trim', explode(',', (string) $only))));
            $known = array_unique(array_merge(...array_values($packages)));
            foreach ($only as $p) {
                if (!in_array($p, $known, true)) {
                    // Commerce packages and anything else outside the open-source release locks never go into a shared store
                    throw new \InvalidArgumentException("$p is not an open-source package of these releases (Commerce packages are never shared)");
                }
            }
            $packages = array_map(static fn (array $l): array => array_values(array_intersect($l, $only)), $packages);
        }
        $pairs = self::pairs($repo, $releases);
        $jobs = self::jobs($pairs, $packages);
        $n = max(1, (int) ($input->getOption('jobs') ?? $rc->coreStoreJobs));
        $output->writeln(sprintf('Building %d jobs (%d diffs) for %s with %d processes into %s', count($jobs), count(array_filter($jobs, static fn (array $j): bool => $j[2] !== null)), implode(', ', $releases), $n, $out));
        if (!is_dir($out)) {
            mkdir($out, 0775, true);
        }
        $failed = self::runJobs($jobs, $n, $out, $rc->appRoot);
        Paths::removeDir($out . '/b' . BuilderVersion::CURRENT . '/.locks');
        $manifest = self::manifest($out, $repo, $releases, $pairs, $packages, $failed);
        file_put_contents($out . '/manifest.json', self::json($manifest));
        $bytes = array_sum(array_map(static fn (string $f): int => (int) filesize("$out/$f"), array_keys($manifest['files'])));
        $output->writeln(sprintf('Done in %.1f s: %d files, %.1f MB; %d failed%s', microtime(true) - $start, count($manifest['files']), $bytes / 1048576, count($failed),
            $failed === [] ? '.' : ': ' . implode('; ', array_map(static fn (array $f): string => "{$f['package']} {$f['job']}: {$f['error']}", $failed))));
        return $failed === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Diffs to ship: consecutive releases, and each release's default core range when both ends are in the set.
     *
     * @param list<string> $releases sorted
     * @return list<array{0: string, 1: string}>
     */
    public static function pairs(\CodeSurface\Core\CoreReleases $versions, array $releases): array
    {
        $pairs = [];
        for ($i = 1; $i < count($releases); $i++) {
            $pairs[$releases[$i - 1] . '..' . $releases[$i]] = [$releases[$i - 1], $releases[$i]];
        }
        foreach ($releases as $r) {
            try {
                $range = (new CoreRangeResolver($versions, $r))->resolve();
            } catch (\InvalidArgumentException) {
                continue;
            }
            if (in_array($range->from, $releases, true) && in_array($range->to, $releases, true)) {
                $pairs["{$range->from}..{$range->to}"] = [$range->from, $range->to];
            }
        }
        ksort($pairs, SORT_STRING);
        return array_values($pairs);
    }

    /**
     * build-diff jobs: each pair's diff for the packages both releases have, and a snapshot for every other package.
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @param array<string, list<string>> $packages release => store packages
     * @return list<array{0: string, 1: string, 2: ?string}> package, from (or the snapshot's release), to
     */
    public static function jobs(array $pairs, array $packages): array
    {
        $jobs = [];
        $covered = [];
        foreach ($pairs as [$f, $t]) {
            foreach (array_intersect($packages[$f] ?? [], $packages[$t] ?? []) as $p) {
                $jobs[] = [$p, $f, $t];
                $covered["$p@$f"] = $covered["$p@$t"] = true;
            }
        }
        foreach ($packages as $r => $list) {
            foreach ($list as $p) {
                if (!isset($covered["$p@$r"])) {
                    $jobs[] = [$p, (string) $r, null];
                }
            }
        }
        // largest first keeps the parallel pool busy to the end
        usort($jobs, static fn (array $a, array $b): int => (int) str_starts_with($b[0], CorePackages::PART_PREFIX) <=> (int) str_starts_with($a[0], CorePackages::PART_PREFIX) ?: strcmp($a[0], $b[0]) ?: strcmp($a[1] . $a[2], $b[1] . $b[2]));
        return $jobs;
    }

    /**
     * Runs build-diff children (--shared-build: independent of this instance) into the store root $out.
     *
     * @param list<array{0: string, 1: string, 2: ?string}> $jobs
     * @return list<array{package: string, job: string, error: string}>
     */
    public static function runJobs(array $jobs, int $n, string $out, ?string $appRoot): array
    {
        $bin = Paths::toolRoot() . '/bin/code-surface';
        $queue = $jobs;
        $running = [];
        $failed = [];
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $n) {
                [$p, $f, $t] = array_shift($queue);
                $proc = new Process(\CodeSurface\Support\PhpWorker::command([$bin, 'build-diff', $p, $f, ...($t !== null ? [$t] : []), '--store=' . $out, '--shared-build', ...($appRoot !== null ? ['--app-root=' . $appRoot] : [])]));
                $proc->setTimeout(null);
                $proc->start();
                $running[] = [$proc, $p, $t !== null ? "$f..$t" : $f];
            }
            usleep(50000);
            foreach ($running as $i => [$proc, $p, $job]) {
                if ($proc->isRunning()) {
                    continue;
                }
                if (!$proc->isSuccessful()) {
                    $failed[] = ['error' => self::error($proc->getErrorOutput() . $proc->getOutput()), 'job' => $job, 'package' => $p];
                }
                unset($running[$i]);
            }
        }
        usort($failed, static fn (array $a, array $b): int => strcmp($a['package'] . $a['job'], $b['package'] . $b['job']));
        return $failed;
    }

    /** The exception message of a failed console run, without the usage lines. */
    private static function error(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== '' && !str_starts_with($l, 'In ') && !str_starts_with($l, 'build-diff ')));
        return mb_substr(implode(' ', $lines), 0, 300);
    }

    /**
     * @param list<string> $releases
     * @param list<array{0: string, 1: string}> $pairs
     * @param array<string, list<string>> $packages
     * @param list<array{package: string, job: string, error: string}> $failed
     * @return array<string, mixed>
     */
    private static function manifest(string $out, CoreRepoSource $repo, array $releases, array $pairs, array $packages, array $failed): array
    {
        $files = [];
        $gen = 'b' . BuilderVersion::CURRENT;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$out/$gen", \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->isFile()) {
                $files[substr($f->getPathname(), strlen($out) + 1)] = hash_file('sha256', $f->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        $commits = [];
        foreach ($releases as $r) {
            $commits[$r] = $repo->commit($r);
        }
        return [
            'builder_version' => BuilderVersion::CURRENT,
            'builder_versions' => BuilderVersion::map()[BuilderVersion::CURRENT],
            'diffs' => array_map(static fn (array $p): string => "{$p[0]}..{$p[1]}", $pairs),
            'failed' => $failed,
            'files' => $files,
            'kind' => 'code-surface core store',
            'packages' => array_map('count', $packages),
            'release_commits' => $commits,
            'releases' => $releases,
            'tool_version' => \CodeSurface\App\ToolInfo::VERSION,
        ];
    }

    /** Checks every file against the manifest: changed, missing and unlisted files fail. */
    public static function verify(OutputInterface $output, string $out): int
    {
        $manifest = json_decode((string) @file_get_contents("$out/manifest.json"), true);
        if (!is_array($manifest) || !isset($manifest['files'], $manifest['builder_version'])) {
            $output->writeln("<error>No manifest.json in $out</error>");
            return Command::FAILURE;
        }
        $problems = [];
        if ($manifest['builder_version'] !== BuilderVersion::CURRENT) {
            $problems[] = "built for generation b{$manifest['builder_version']}, this tool reads b" . BuilderVersion::CURRENT;
        }
        foreach ($manifest['files'] as $rel => $sha) {
            if (!is_file("$out/$rel")) {
                $problems[] = "missing $rel";
            } elseif (hash_file('sha256', "$out/$rel") !== $sha) {
                $problems[] = "changed $rel";
            }
        }
        $gen = "$out/b{$manifest['builder_version']}";
        if (is_dir($gen)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($gen, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = substr($f->getPathname(), strlen($out) + 1);
                if ($f->isFile() && !isset($manifest['files'][$rel])) {
                    $problems[] = "not in the manifest: $rel";
                }
            }
        }
        foreach ($manifest['failed'] ?? [] as $f) {
            $problems[] = "built with a failure: {$f['package']} {$f['job']}";
        }
        if ($problems !== []) {
            $output->writeln(sprintf('<error>%d problem(s):</error> %s', count($problems), implode('; ', array_slice($problems, 0, 20)) . (count($problems) > 20 ? '; …' : '')));
            return Command::FAILURE;
        }
        $output->writeln(sprintf('OK: %d files match the manifest (generation b%d, releases %s)', count($manifest['files']), $manifest['builder_version'], implode(', ', $manifest['releases'])));
        return Command::SUCCESS;
    }

    /** Sorted keys at every level, one file per line diff-friendly, no timestamps. */
    private static function json(array $data): string
    {
        $sort = static function (mixed $v) use (&$sort): mixed {
            if (is_array($v) && !array_is_list($v)) {
                ksort($v, SORT_STRING);
            }
            return is_array($v) ? array_map($sort, $v) : $v;
        };
        return json_encode($sort($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }
}
