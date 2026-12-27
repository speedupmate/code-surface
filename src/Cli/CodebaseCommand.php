<?php

declare(strict_types=1);

namespace CodeSurface\Cli;

use CodeSurface\Check\CheckService;
use CodeSurface\Check\RangeResolver;
use CodeSurface\Codebase\CodebaseIndexer;
use CodeSurface\Codebase\CodebaseRepo;
use CodeSurface\Mcp\Tools;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\GitReader;
use CodeSurface\Store\SurfacesBranch;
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
 * Indexes of whole codebases, for questions where their code is not at hand:
 *
 * - `codebase index <Git repository>`: reads one commit (committed files only) and writes the branch `surface/<name>`
 * - `codebase find <words>`: lines of all indexes that contain every word
 * - `codebase list`: the codebases with their commit
 */
#[AsCommand(name: 'codebase', description: 'Indexes of codebases in Git repositories, a branch each: `codebase index <Git repository>`, `codebase find <words>`, `codebase list`')]
final class CodebaseCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('action', InputArgument::REQUIRED, 'index, find or list');
        $this->addArgument('what', InputArgument::OPTIONAL | InputArgument::IS_ARRAY, 'index: the Git repository of the codebase (a checkout or a bare repository, only read); find: words that a line must all contain');
        $this->addOption('repo', null, InputOption::VALUE_REQUIRED, 'Bare repository with the indexes (default: setting surfaces_repo_private; find and list also read the other private ones in its folder)');
        $this->addOption('name', null, InputOption::VALUE_REQUIRED, 'index: name of the codebase (default: the folder name)');
        $this->addOption('ref', null, InputOption::VALUE_REQUIRED, 'index: branch, tag or commit to read', 'HEAD');
        $this->addOption('check', null, InputOption::VALUE_NEGATABLE, 'index: also store the findings of `check` (default: yes; --no-check to skip)', true);
        $this->addOption('range', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'index: versions to check, as <package>:<from>..<to>; repeat it for more packages');
        $this->addOption('core-from', null, InputOption::VALUE_REQUIRED, 'index: Magento range start for the check');
        $this->addOption('core-to', null, InputOption::VALUE_REQUIRED, 'index: Magento range end for the check');
        $this->addOption('in', null, InputOption::VALUE_REQUIRED, 'find: uses, offers, check, or several with commas', 'uses,offers');
        $this->addOption('codebase', null, InputOption::VALUE_REQUIRED, 'find: only codebases whose name contains this');
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'find: lines shown per codebase; all are counted', '5');
        $this->addOption('app-root', null, InputOption::VALUE_REQUIRED, 'Magento application root (default: discovered)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rc = RuntimeConfig::fromInput($input);
        $repo = rtrim((string) ($input->getOption('repo') ?? $rc->surfacesRepoPrivate), '/');
        $read = $input->getOption('repo') === null ? CodebaseRepo::of($rc) : new CodebaseRepo([$repo]);
        $what = array_values((array) $input->getArgument('what'));
        switch ($input->getArgument('action')) {
            case 'index':
                $this->index($rc, $repo, count($what) === 1 ? (string) $what[0] : throw new \InvalidArgumentException('codebase index needs one Git repository'), $input, $output);
                return 0;
            case 'list':
                foreach ($read->names() as $n) {
                    $m = $read->manifest($n);
                    $output->writeln("$n\t" . substr((string) $m['commit'], 0, 12) . "\t{$m['committed']}\t" . implode(', ', $m['packages']), OutputInterface::OUTPUT_RAW);
                }
                return 0;
            case 'find':
                $words = Tools::words(implode(' ', $what)) ?? throw new \InvalidArgumentException('codebase find needs at least one word');
                $found = $read->find($words, self::files((string) $input->getOption('in')), $input->getOption('codebase'), max(0, (int) $input->getOption('limit')));
                foreach ($found['codebases'] as $name => $c) {
                    $output->writeln("$name ({$c['total']})", OutputInterface::OUTPUT_RAW);
                    foreach ($c['lines'] as $line) {
                        $output->writeln("  $line", OutputInterface::OUTPUT_RAW);
                    }
                }
                if (isset($found['words'])) {
                    $output->writeln('No line has all words. Lines per word: ' . implode(', ', array_map(static fn (string $w, int $n): string => "$w $n", array_keys($found['words']), $found['words'])), OutputInterface::OUTPUT_RAW);
                }
                $output->writeln(sprintf('%d of %d codebases, %d lines. %s', count($found['codebases']), $found['searched'], $found['total'], CodebaseRepo::LIMITS), OutputInterface::OUTPUT_RAW);
                return 0;
        }
        throw new \InvalidArgumentException('Unknown action ' . $input->getArgument('action') . ': use index, find or list');
    }

    /** @return list<string> */
    public static function files(string $in): array
    {
        $files = array_values(array_unique(array_filter(array_map('trim', explode(',', $in)))));
        if ($files === [] || array_diff($files, CodebaseRepo::FILES) !== []) {
            throw new \InvalidArgumentException("Not a part of the index: $in. Use " . implode(', ', CodebaseRepo::FILES));
        }
        return $files;
    }

    private function index(RuntimeConfig $rc, string $repo, string $from, InputInterface $input, OutputInterface $output): void
    {
        if (!CodebaseRepo::isPrivate($repo)) {
            throw new \InvalidArgumentException("An index names the classes and files of a codebase: it only goes into a repository whose name ends in private, not $repo");
        }
        $path = realpath($from);
        if ($path === false || !is_dir($path)) {
            throw new \InvalidArgumentException("No such folder: $from");
        }
        $name = strtolower((string) ($input->getOption('name') ?? basename($path, '.git')));
        if (!CodebaseRepo::isName($name)) {
            throw new \InvalidArgumentException("Not usable as a name: $name (letters, digits, dots, - and _); give one with --name");
        }
        if (is_dir($repo) && isset(SurfacesBranch::all(new GitReader($repo))[CodebaseRepo::PREFIX . $name])) {
            throw new \InvalidArgumentException("$name is a release in $repo; give the codebase another name with --name");
        }
        $git = new GitReader($path);
        $ref = (string) $input->getOption('ref');
        $commit = trim($git->tryRun('rev-parse', '--verify', '--quiet', '--end-of-options', "$ref^{commit}") ?? throw new \InvalidArgumentException("$path is not a Git repository with a commit $ref"));
        $temp = (string) (realpath($rc->tempRoot) ?: $rc->tempRoot) . '/code-surface-codebase-' . bin2hex(random_bytes(6));
        mkdir("$temp/code", 0700, true);
        try {
            $git->run('archive', '--format=tar', '-o', "$temp/code.tar", $commit);
            (new Process(['tar', '-xf', "$temp/code.tar", '-C', "$temp/code"]))->setTimeout(600)->mustRun();
            unlink("$temp/code.tar");
            // committed third-party and generated code is not this codebase's
            foreach (['vendor', 'generated', 'var', 'pub/static'] as $other) {
                Paths::removeDir("$temp/code/$other");
            }
            [$checks, $why] = $input->getOption('check') ? $this->checks($rc, "$temp/code", "$temp/checks", $input) : [[], 'not asked for'];
            $index = (new CodebaseIndexer())->index("$temp/code", $checks);
            mkdir("$temp/branch", 0700);
            foreach ($index['files'] as $file => $content) {
                file_put_contents("$temp/branch/$file", $content);
            }
            $manifest = ['codebase' => $name, 'commit' => $commit, 'committed' => trim($git->run('show', '-s', '--format=%cs', $commit)), 'kind' => 'code-surface codebase'] + $index['facts'] + ($why === null ? [] : ['not_checked' => $why]);
            ksort($manifest, SORT_STRING);
            file_put_contents("$temp/branch/manifest.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            $r = ReproducibleCommit::write($repo, CodebaseRepo::PREFIX . $name, "$temp/branch", SurfacesBranch::CODEBASE . $name);
        } finally {
            Paths::removeDir($temp);
        }
        $c = $manifest['counts'];
        $output->writeln(sprintf('%s%s: %d uses, %d offers, %d findings%s%s (%s)', CodebaseRepo::PREFIX, $name, $c['uses.tsv'], $c['offers.tsv'], $c['check.tsv'], $why === null ? '' : ", not checked: $why",
            $manifest['unread'] === [] ? '' : ', not readable: ' . implode(', ', $manifest['unread']), $r['changed'] ? substr($r['commit'], 0, 12) : 'unchanged'), OutputInterface::OUTPUT_RAW);
    }

    /** @return array{0: list<array{package: string, from: string, to: string, report: array<string, mixed>}>, 1: ?string} the reports, and why there are none */
    private function checks(RuntimeConfig $rc, string $code, string $out, InputInterface $input): array
    {
        if (!is_file("$code/composer.json")) {
            return [[], 'no composer.json in the root'];
        }
        $service = new CheckService($rc, $rc->appRoot, $rc->store(), $out);
        $byDefault = $input->getOption('core-from') === null && $input->getOption('core-to') === null;
        $results = $service->run($code, null, null, null, true, $input->getOption('core-from'), $input->getOption('core-to'), $byDefault, false, RangeResolver::parse($input->getOption('range')));
        $checks = array_map(static fn (array $r): array => ['package' => $r['range']->package, 'from' => $r['range']->from, 'to' => $r['range']->to, 'report' => $r['report']], $results);
        return [$checks, $checks === [] ? 'no package it requires has two versions to compare' : null];
    }
}
