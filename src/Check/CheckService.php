<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\App\AppContext;
use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;

/**
 * Runs an extension check for every range; shared by the `check` command and the MCP tool.
 */
final class CheckService
{
    /** Builds the core source once, when a core package is needed. */
    private readonly \Closure $coreSource;

    /**
     * @param \CodeSurface\Core\CoreSource|null $core core source to use (tests); default: from the configuration
     * @param bool $buildCore build missing core snapshots and diffs (CLI check, warm); false: a check that needs a core
     *        diff the store lacks skips core and names the warm command (MCP)
     */
    public function __construct(
        private readonly \CodeSurface\Runtime\RuntimeConfig $rc,
        private readonly ?string $appRoot,
        private readonly string $store,
        private readonly string $reportRoot,
        private readonly ?string $compat = null,
        ?\CodeSurface\Core\CoreSource $core = null,
        private readonly bool $buildCore = true,
    ) {
        $this->coreSource = DiffServiceFactory::coreSource($rc, $core);
        $this->parallel = $buildCore && $core === null && $rc->buildJobs > 1;
    }

    /** Build missing core diffs in child processes: only with the configured core source, which children resolve the same way. */
    private readonly bool $parallel;

    /**
     * Builds the missing diffs of these core ranges in up to build_jobs child processes before they are checked.
     * The store lock keeps two builders off the same snapshot; a child that fails leaves the diff missing,
     * and the check builds it (or reports why) as without parallel builds.
     *
     * @param list<Range> $ranges
     */
    private function prebuild(CheckRun $run, array $ranges): void
    {
        $missing = array_values(array_filter($ranges, static fn (Range $r): bool => !is_file($run->catalog->diffDir($r->package, $r->from, $r->to) . '/diff.json')));
        if (!$this->parallel || count($missing) < 2) {
            return;
        }
        $bin = Paths::toolRoot() . '/bin/code-surface';
        $queue = $missing;
        $running = [];
        while ($queue !== [] || $running !== []) {
            while ($queue !== [] && count($running) < $this->rc->buildJobs) {
                $r = array_shift($queue);
                $p = new \Symfony\Component\Process\Process(\CodeSurface\Support\PhpWorker::command([$bin, 'build-diff', $r->package, $r->from, $r->to, '--store=' . $this->store,
                    ...($this->appRoot !== null ? ['--app-root=' . $this->appRoot] : [])]));
                $p->setTimeout(null);
                $p->start();
                $running[] = $p;
            }
            usleep(50000);
            $running = array_values(array_filter($running, static fn (\Symfony\Component\Process\Process $p): bool => $p->isRunning()));
        }
    }

    /**
     * Whether the last run checked Magento core, and why not: `ran`, `reason` (null when it ran), `range`.
     *
     * @var array{ran: bool, reason: ?string, range: ?string, direction?: ?string, warm?: string, source?: string, commerce_skipped?: list<string>}
     */
    public array $coreStatus = ['ran' => false, 'reason' => 'turned off', 'range' => null];

    /**
     * @param bool $core also check the Magento core packages the extension uses (on by default in the CLI and MCP)
     * @param bool $coreByDefault core is on only because it is the default: a core range that cannot be resolved (e.g. the
     *        installed release is the newest of its line) skips core with a reason instead of failing the check
     * @return list<array{range: Range, dir: string, report: array<string, mixed>}>
     */
    /** @param bool $coreOnly only the Magento core packages the extension uses (compare --extension) */
    public function run(string $extension, ?string $package = null, ?string $from = null, ?string $to = null, bool $core = false, ?string $coreFrom = null, ?string $coreTo = null, bool $coreByDefault = false, bool $coreOnly = false, array $named = []): array
    {
        if ($named !== [] && $package !== null) {
            throw new \InvalidArgumentException('Give either one package or ranges per package, not both.');
        }
        $this->coreStatus = ['ran' => false, 'reason' => $core ? 'only the asked package is checked (package filter); core runs for whole checks' : 'turned off', 'range' => null];
        $this->busy = [];
        $this->skipped = [];
        $this->newer = [];
        $this->commerceSkipped = [];
        $run = $this->open($extension);
        if (!$coreOnly) {
            $this->resolveRanges($run, $package, $from, $to, $named);
        }
        $this->extractUsages($run);
        $run->ranges = array_values(array_filter($run->ranges, fn (Range $range): bool => $this->checkAndRecord($run, $range)));
        if (!$coreOnly) {
            foreach (\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->addedByUse()) as $added) {
                $this->addByUse($run, $added, $package);
            }
            if ($package === null) {
                $this->addUsed($run);
            }
        }
        $before = [$run->runs, $run->ranges, $run->matched, $run->checkedClasses];
        $this->coreMissing = [];
        $coreRange = $core && $package === null ? $this->checkCore($run, $coreFrom, $coreTo, $coreByDefault) : null;
        $chain = $this->expandForChains($run, $coreRange);
        if ($this->coreMissing !== []) {
            // not built yet and this caller does not build core: no partial core answer; say what to run
            [$run->runs, $run->ranges, $run->matched, $run->checkedClasses] = $before;
            $this->addedForChains = [];
            $this->chainExpansion = null;
            $missing = array_values(array_unique($this->coreMissing));
            $this->coreStatus = ['ran' => false, 'reason' => sprintf('core not built yet: %d core package(s) this check needs are not in the store (%s); run: %s',
                count($missing), implode(', ', array_slice($missing, 0, 5)) . (count($missing) > 5 ? ', …' : ''), $this->warmCommand($run, $coreFrom, $coreTo)), 'range' => null,
                'warm' => $this->warmCommand($run, $coreFrom, $coreTo)];
            $chain = $this->mergedIndex($run);
        }
        $this->recheckWithChains($run, $chain);
        if ($this->coreStatus['ran']) {
            $this->verifyInstalled($run);
        }
        if ($this->coreStatus['ran']) {
            // where the core snapshots came from: the shared core store, this instance's store, or both
            $from = [];
            foreach ($run->runs as [$range]) {
                if (\CodeSurface\Core\CorePackages::isCore($range->package)) {
                    foreach ([$range->from, $range->to] as $v) {
                        $from[$run->catalog->isShared($range->package, $v) ? 'shared' : 'local'] = true;
                    }
                }
            }
            $this->coreStatus['source'] = count($from) > 1 ? 'mixed' : (array_key_first($from) ?? 'local');
            if ($this->commerceSkipped !== []) {
                $this->coreStatus['commerce_skipped'] = array_values(array_unique($this->commerceSkipped));
            }
        }
        return $this->writeReports($run);
    }

    /** The extension folder, its composer.json, and the sources and store the run reads. */
    private function open(string $extension): CheckRun
    {
        $folder = (string) realpath($extension);
        $composer = $folder === '' ? null : json_decode((string) @file_get_contents("$folder/composer.json"), true);
        $theme = $folder === '' ? null : Theme::of($folder);
        if ($theme !== null && !is_file("$folder/composer.json")) {
            // themes in app/design seldom have one
            $composer = ['name' => strtolower($theme->code)];
        }
        if (!is_array($composer)) {
            throw new \InvalidArgumentException("Not an extension folder with composer.json, and not a theme: $extension");
        }
        $name = (string) ($composer['name'] ?? basename($folder));
        if (isset($composer['name']) && !\CodeSurface\Store\StoreLayout::isPackage($name)) {
            // the report folder is named after it
            throw new \InvalidArgumentException("The name in $folder/composer.json is not a composer package name: $name");
        }
        $relPath = $this->appRoot !== null && Paths::isInside($folder, $this->appRoot) ? substr($folder, strlen($this->appRoot) + 1) : basename($folder);
        $commit = is_dir("$folder/.git") ? trim((string) (new GitReader($folder))->tryRun('rev-parse', 'HEAD')) : null;
        $resolver = new SourceResolver(AppContext::locatorOrNull($this->rc, $this->appRoot), PackageConfig::load(), $this->appRoot, $this->coreSource, AppContext::sourcesRepos($this->rc), $this->rc->tempRoot, surfaces: \CodeSurface\App\DiffServiceFactory::surfaces($this->rc));
        return new CheckRun($folder, $composer, $name, $relPath, $commit, $resolver, DiffServiceFactory::catalog($this->store, $this->rc), $theme);
    }

    /** Ranges of the rule packs' packages the extension requires (or the one asked for). */
    private function resolveRanges(CheckRun $run, ?string $package, ?string $from, ?string $to, array $named = []): void
    {
        $resolver = $run->resolver;
        $run->rangeResolver = new RangeResolver(
            static fn (string $p): array => $resolver->for($p)->tags(),
            static fn (string $p, string $t): array => (array) (json_decode((string) $resolver->for($p)->file($t, 'composer.json'), true)['require'] ?? []),
            self::installedVersions($this->appRoot),
            $named,
        );
        foreach ($package === null ? array_keys((array) ($run->composer['require'] ?? [])) : [$package] as $p) {
            $needs = \CodeSurface\Pack\Packs::neededFor((string) $p);
            if ($needs !== null) {
                $this->skipped[(string) $p] = "not checked: $needs";
            }
        }
        $run->ranges = $run->rangeResolver->resolve((array) ($run->composer['require'] ?? []), $package, $from, $to);
        $this->skipped += $run->rangeResolver->without;
        if ($to === null) {
            $this->newer = $run->rangeResolver->notAllowed((array) ($run->composer['require'] ?? []), $package);
        }
        if ($run->theme !== null) {
            $run->parentPackages = array_values(array_diff($run->theme->parentPackages($this->appRoot), [$run->name]));
            $this->addParentTheme($run, $run->rangeResolver, $package, $from, $to);
        }
    }

    /**
     * The packages of a theme's parent that its composer.json does not require, as for Magento core: from the installed
     * version to the newest; on the newest, from the newest version of the line before to the installed one.
     */
    private function addParentTheme(CheckRun $run, RangeResolver $resolver, ?string $package, ?string $from, ?string $to): void
    {
        $given = $run->ranges === []; // --from/--to belong to the main package
        foreach ($run->parentPackages as $n => $p) {
            if (($package !== null && $package !== $p) || in_array($p, $run->packages(), true)) {
                continue;
            }
            [$f, $t] = $given && ($n === 0 || $package === $p) ? [$from, $to] : [null, null];
            $installed = Theme::installedVersion($this->appRoot, $p);
            try {
                $tags = \CodeSurface\Version\VersionOrder::sort(array_values(array_filter($run->resolver->for($p)->tags(), \CodeSurface\Version\VersionOrder::isStable(...))));
                if ($f === null && $installed === null) {
                    $this->skipped[$p] = 'not checked: the theme builds on it, but it is not installed; name the versions with from and to';
                    continue;
                }
                $older = array_values(array_filter($tags, static fn (string $v): bool => \CodeSurface\Version\VersionOrder::compare($v, (string) $installed) < 0));
                $newest = $tags === [] ? null : $tags[count($tags) - 1];
                if ($f === null && $t === null && $newest !== null && \CodeSurface\Version\VersionOrder::compare((string) $installed, $newest) >= 0) {
                    $line = implode('.', array_slice(explode('.', (string) $installed), 0, 2)) . '.';
                    $before = array_values(array_filter($older, static fn (string $v): bool => !str_starts_with($v, $line))) ?: $older;
                    $range = $before === [] ? null : new Range($p, $before[count($before) - 1], (string) $installed, "parent theme: installed $installed is the newest; from the newest version of the line before");
                } else {
                    $range = $resolver->range($p, '*', $f ?? $installed, $t);
                    $range = $range === null ? null : new Range($p, $range->from, $range->to, 'parent theme: ' . ($f === null ? "installed $installed" : '--from') . ' to ' . ($t === null ? 'the newest' : '--to'));
                }
            } catch (\InvalidArgumentException $e) {
                if ($f !== null || $t !== null) {
                    throw $e;
                }
                $this->skipped[$p] = 'not checked: ' . $e->getMessage();
                continue;
            } catch (\RuntimeException $e) {
                $this->skipped[$p] = 'not checked: ' . $e->getMessage();
                continue;
            }
            if ($range !== null) {
                $run->ranges[] = $range;
            }
        }
        // the theme itself first: what it has is not looked up in the others
        $parent = $run->parentPackages[0] ?? null;
        usort($run->ranges, static fn (Range $a, Range $b): int => ($b->package === $parent) <=> ($a->package === $parent));
    }

    /** The extension's raw usages: PHP, XML and templates. */
    private function extractUsages(CheckRun $run): void
    {
        $run->ctx = ExtensionTree::context($run->folder);
        $run->phpUsages = new PhpUsages();
        $run->raws = [...$run->phpUsages->extract($run->ctx), ...(new XmlUsages())->extract($run->ctx), ...(new TemplateUsages())->extract($run->ctx)];
    }

    /**
     * Checks one range against its diff (built when missing), with this package's snapshots only.
     *
     * @return array{0: string, 1: array<string, mixed>, 2: array{0: string, 1: string}} diff.json, Checker result, from/to snapshots
     */
    private function checkRange(CheckRun $run, Range $range): array
    {
        $catalog = $run->catalog;
        $diffFile = $catalog->diffDir($range->package, $range->from, $range->to) . '/diff.json';
        if (!is_file($diffFile) || \CodeSurface\Diff\DiffService::incomplete($diffFile)) {
            $run->diffService ??= DiffServiceFactory::fromOptions($this->appRoot, $this->store, null, $this->compat, $catalog, $this->rc, $this->coreSource);
            $run->diffService->ensure($range->package, $range->from, $range->to);
        }
        $diff = (string) file_get_contents($diffFile);
        $fromJson = (string) file_get_contents($catalog->snapshotPath($range->package, $range->from));
        $toJson = (string) file_get_contents($catalog->snapshotPath($range->package, $range->to));
        return [$diff, (new Checker())->check($range->package, $run->rawsFor($range->package), $fromJson, $toJson, $diff, null, self::newVersion($run, [$range->package => $toJson])), [$fromJson, $toJson]];
    }

    /**
     * Snapshots of the installed release without a verification for them (read from the shared core store) are
     * verified against vendor/ now and logged, so reports say vendor@<release> as after a local build.
     */
    private function verifyInstalled(CheckRun $run): void
    {
        $source = ($this->coreSource)();
        $installed = $source->installedVersion();
        if ($installed === null) {
            return;
        }
        $log = \CodeSurface\Core\CoreVerificationLog::read($this->rc->dataDir);
        $pipeline = null;
        foreach ($run->runs as [$range]) {
            if (!\CodeSurface\Core\CorePackages::isCore($range->package) || !in_array($installed, [$range->from, $range->to], true)) {
                continue;
            }
            $json = (string) file_get_contents($run->catalog->snapshotPath($range->package, $installed));
            if (\CodeSurface\Core\CoreVerificationLog::covers($log["{$range->package}@$installed"] ?? null, hash('sha256', $json), !$run->catalog->isShared($range->package, $installed))) {
                continue;
            }
            $pipeline ??= new \CodeSurface\Build\BuildPipeline(\CodeSurface\Extractor\DefaultExtractors::registry(), new \CodeSurface\Source\LocalCloneSource($this->appRoot, $this->rc->tempRoot),
                new StoreLayout($this->store), PackageConfig::load(), BuilderVersion::CURRENT, $this->rc->dataDir);
            $pipeline->verifySnapshot($source, $range->package, $installed, $json);
        }
    }

    /**
     * What would resolve an unresolved compat layer. The message names the package whose versions are missing
     * ("No magewirephp/magewire version satisfies ~3.8.0 …"). When that package comes from a clone that already has
     * every stable tag of its own remote (from the last doctor/clones list), fetching cannot help: the remote itself
     * lacks the versions (a fork); the hint names it and the package's upstream. Otherwise: fetch the tags.
     */
    private function compatHint(CheckRun $run, string $message): string
    {
        $package = preg_match('~^No (\S+) version satisfies~', $message, $m) === 1 ? $m[1] : null;
        $source = null;
        try {
            $source = $package === null ? null : $run->resolver->for($package);
        } catch (\RuntimeException) {
        }
        if (!$source instanceof \CodeSurface\Source\ClonePathSource || $package === null) {
            return self::compatHintFor($message, null, [], null, null, null);
        }
        $cached = \CodeSurface\Source\CloneTags::cached($this->rc->dataDir, $source->clone);
        return self::compatHintFor($message, $source->clone, $source->cloneTags(), $cached === null ? null : (array) $cached['tags'], self::originOf($source->clone), PackageConfig::load()->publicUrl($package));
    }

    /**
     * The clone's origin URL, read with the allow-listed `config --get` (shop clones allow read-only subcommands only;
     * `git remote get-url` threw in shop-square, whose Magewire clone is a fork, and failed every check there).
     */
    public static function originOf(string $clone): ?string
    {
        $url = trim((string) (new GitReader($clone))->tryRun('config', '--get', 'remote.origin.url'));
        return $url === '' ? null : $url;
    }

    /**
     * @param list<string> $localTags tags of the package's clone
     * @param list<string>|null $remoteTags the clone's remote tags from the last doctor/clones list, null when unknown
     */
    public static function compatHintFor(string $message, ?string $clone, array $localTags, ?array $remoteTags, ?string $origin, ?string $upstream): string
    {
        if ($message === \CodeSurface\Diff\CoverageUnknown::REASON) {
            return 'Installing the rule pack and checking again resolves it.';
        }
        $fetch = 'Fetching the missing tags (`clones fetch-tags`, with the instance owner\'s OK) and checking again resolves it.';
        if ($clone === null || preg_match('~^No (\S+) version satisfies (\S+)~', $message, $m) !== 1) {
            return $fetch;
        }
        if ($remoteTags === null) {
            return $fetch . ' (Whether its remote has them is unknown: run `doctor` or `clones list`.)';
        }
        if (\CodeSurface\Source\CloneTags::compare($localTags, $remoteTags)['missing'] !== []) {
            return $fetch;
        }
        $wanted = $m[2] !== 'the' ? $m[2] : null;
        $show = static fn (string $url): string => (string) preg_replace('~^(?:[a-z][a-z+.-]*://(?:[^/@]*@)?|git@)[^/:]+(?::\d+(?=/))?[/:]|\.git$~', '', $url);
        $o = $origin === null ? 'its origin' : $show($origin);
        return "The clone of {$m[1]} ($clone) already has every tag of its remote $o, which has no version" . ($wanted !== null ? " satisfying $wanted" : '')
            . '; fetching cannot help. ' . ($upstream !== null && $show($upstream) !== $o
                ? "The package's upstream is " . $show($upstream) . " ($upstream): point the clone at it, or remove the clone so the tool reads the upstream, with the instance owner's OK."
                : 'Its versions come from another remote; ask the instance owner.');
    }

    /** @var list<string> core packages a non-building run found missing */
    private array $coreMissing = [];

    /** The command that builds what a default check of this extension needs. */
    private function warmCommand(CheckRun $run, ?string $coreFrom, ?string $coreTo): string
    {
        return Paths::toolRoot() . '/bin/code-surface warm ' . $run->folder . ($coreFrom !== null ? " --core-from=$coreFrom" : '') . ($coreTo !== null ? " --core-to=$coreTo" : '');
    }

    /** @var list<string> Adobe Commerce packages a check needed but skipped: open-source core only */
    public array $commerceSkipped = [];

    /**
     * An Adobe Commerce package: the shop is Commerce, has the package installed, and neither end of the range has it
     * in the release's open-source lock. Never built, looked up or shared.
     */
    private function isCommerce(Range $range): bool
    {
        $source = ($this->coreSource)();
        $installed = $source->installed();
        $name = \CodeSurface\Core\CorePackages::composerName($range->package);
        return $installed !== null && $installed->edition === 'commerce' && $installed->package($name) !== null
            && $source->versions()->packageVersion($range->from, $name) === null && $source->versions()->packageVersion($range->to, $name) === null;
    }

    /** Checks and records a range; a range another process is still building past store_lock_timeout is skipped as busy. */
    private function checkAndRecord(CheckRun $run, Range $range): bool
    {
        if (\CodeSurface\Core\CorePackages::isCore($range->package) && $this->isCommerce($range)) {
            $this->commerceSkipped[] = $range->package;
            return false;
        }
        if (!$this->buildCore && \CodeSurface\Core\CorePackages::isCore($range->package)
            && !is_file($run->catalog->diffDir($range->package, $range->from, $range->to) . '/diff.json')) {
            $this->coreMissing[] = $range->package;
            return false;
        }
        try {
            $this->record($run, $range, ...$this->checkRange($run, $range));
            return true;
        } catch (\CodeSurface\Store\StoreBusy $e) {
            $this->busy[$range->package] = $e->getMessage();
            return false;
        }
    }

    /** @var array<string, string> packages skipped because another process was building them */
    public array $busy = [];

    /** @var array<string, string> required packages whose newest release composer.json does not allow: package => what to do */
    public array $newer = [];

    /** @var array<string, string> packages not checked, with the reason (a clone without the era's line) */
    public array $skipped = [];

    /** @param array<string, mixed> $result @param array{0: string, 1: string} $snapshots */
    private function record(CheckRun $run, Range $range, string $diff, array $result, array $snapshots): void
    {
        $run->matched += $result['matched'];
        if ($range->package === ($run->parentPackages[0] ?? null)) {
            $run->fromParent = array_filter($result['matched'], static fn (int $n): bool => $run->raws[$n]->how === 'template-override', ARRAY_FILTER_USE_KEY);
        }
        foreach ($snapshots as $json) {
            foreach (json_decode($json, true)['items'] as $i) {
                if ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'class:')) {
                    $run->checkedClasses[strtolower(substr($i['key'], 6))] = substr($i['key'], 6);
                }
            }
        }
        $run->runs[] = [$range, $diff, $result];
    }

    /**
     * A package that is rarely required but used (e.g. a default theme's templates, layout and JS): add it when a usage
     * matches nothing else but its snapshot, with the range of its sibling from composer.json.
     */
    private function addByUse(CheckRun $run, \CodeSurface\Pack\AddedByUse $added, ?string $package): void
    {
        $name = $added->package;
        if (($package !== null && $package !== $name) || $name === $run->name || in_array($name, $run->packages(), true)) {
            return;
        }
        $left = array_diff_key($run->rawsFor($name), $run->matched);
        $constraint = (string) ($run->composer['require'][$added->lineOf] ?? '*');
        if ($left === [] || $run->rangeResolver === null) {
            return;
        }
        // the lines of the sibling's own range, when it is checked: it may start at the installed or a named version
        $sibling = array_values(array_filter($run->ranges, static fn (Range $r): bool => $r->package === $added->lineOf))[0] ?? null;
        // the range starts in the line of the check's era, not at the oldest tag a clone happens to
        // have: a shallow clone with 0.1.0 and 1.5.5 would otherwise give 0.1.0..1.5.5
        $line = static fn (string $v): string => implode('.', array_slice(explode('.', $v), 0, 2));
        $era = $run->rangeResolver->era($added, $run->ranges, $constraint) ?? ($sibling === null ? null : [$line($sibling->from), "the line of the {$added->lineOfName} this check starts from"]);
        try {
            $tags = array_values(array_filter($run->resolver->for($name)->tags(), \CodeSurface\Version\VersionOrder::isStable(...)));
            $from = null;
            if ($era !== null) {
                $inLine = \CodeSurface\Version\VersionOrder::sort(array_values(array_filter($tags, static fn (string $t): bool => str_starts_with($t . '.', $era[0] . '.')
                    && \CodeSurface\Version\Constraints::satisfies($t, $constraint))));
                if ($inLine === []) {
                    $lines = array_values(array_unique(array_map(static fn (string $t): string => implode('.', array_slice(explode('.', $t), 0, 2)), \CodeSurface\Version\VersionOrder::sort($tags))));
                    $this->skipped[$name] = "not checked: its clone has no {$era[0]}.x tag (lines " . (implode(', ', $lines) ?: 'none') . "), {$era[1]}; `clones fetch-tags` (with the instance owner's OK) adds it";
                    return;
                }
                $from = $inLine[count($inLine) - 1];
            }
            $end = $sibling === null ? [] : array_values(array_filter($tags, static fn (string $t): bool => $line($t) === $line($sibling->to)));
            $range = $era === null ? $run->rangeResolver->used($name, []) : $run->rangeResolver->range($name, $constraint, $from, $end === [] ? null : \CodeSurface\Version\VersionOrder::sort($end)[count($end) - 1]);
        } catch (\InvalidArgumentException | \RuntimeException) {
            $range = null; // no source of the package in this instance, or nothing newer than the era's tag
        }
        if ($range === null) {
            if ($era === null) {
                $this->nameUsed($run, $name);
            }
            return;
        }
        $why = $era === null ? $range->reason : "from: newest {$era[0]}.x, {$era[1]}; to: newest allowed by $constraint";
        try {
            [$diff, $result, $snapshots] = $this->checkRange($run, $range);
        } catch (\CodeSurface\Store\StoreBusy $e) {
            $this->busy[$name] = $e->getMessage();
            return;
        }
        if (array_intersect_key($result['matched'], $left) !== []) {
            $range = new Range($name, $range->from, $range->to, "added: usages match only the {$added->name}; $why");
            $this->record($run, $range, $diff, $result, $snapshots);
            $run->ranges[] = $range;
        }
    }

    /** Usages that name a package's code; a layout handle or an event name can belong to any package. */
    private const NAMES_CODE = ['extends', 'implements', 'plugin', 'preference', 'di-type', 'di-argument', 'di-object', 'new', 'static-call', 'const', 'class-ref', 'type-hint', 'instance-call',
        'inherited-call', 'inherited-property', 'chained-call', 'layout-class', 'layout-argument', 'layout-template', 'template-id', 'template-override', 'config-method', 'acl-resource'];

    /** Packages the extension uses without requiring them: checked when their versions are known, else named in the answer. */
    private function addUsed(CheckRun $run): void
    {
        foreach (RangeResolver::all() as $name) {
            if ($run->rangeResolver === null || $name === $run->name || in_array($name, $run->packages(), true) || in_array($name, $run->requires(), true)
                || isset($this->skipped[$name]) || isset($this->busy[$name]) || \CodeSurface\Pack\Packs::neededFor($name) !== null) {
                continue;
            }
            $left = $this->naming($run, $name);
            if ($left === []) {
                return;
            }
            try {
                $range = $run->rangeResolver->used($name, $run->ranges);
                if ($range === null) {
                    $this->nameUsed($run, $name);
                    continue;
                }
                [$diff, $result, $snapshots] = $this->checkRange($run, $range);
            } catch (\CodeSurface\Store\StoreBusy $e) {
                $this->busy[$name] = $e->getMessage();
                continue;
            } catch (\InvalidArgumentException | \RuntimeException) {
                continue; // no source of the package here
            }
            if (array_intersect_key($result['matched'], $left) !== []) {
                $this->record($run, $range, $diff, $result, $snapshots);
                $run->ranges[] = $range;
            }
        }
    }

    /** @return array<int, RawUsage> usages no package resolved that name code */
    private function naming(CheckRun $run, string $package): array
    {
        return array_filter(array_diff_key($run->rawsFor($package), $run->matched), static fn (RawUsage $r): bool => in_array($r->how, self::NAMES_CODE, true));
    }

    /** Says that a package is used whose versions nothing here tells. */
    private function nameUsed(CheckRun $run, string $package): void
    {
        try {
            $newest = \CodeSurface\Version\VersionOrder::sort(array_values(array_filter($run->resolver->for($package)->tags(), \CodeSurface\Version\VersionOrder::isStable(...))));
            $newest = $newest === [] ? null : $newest[count($newest) - 1];
            $installed = self::installedVersions($this->appRoot)[$package] ?? null;
            if ($newest === null || ltrim((string) $installed, 'v') === $newest) {
                return; // nothing newer to compare with
            }
            if (!$run->catalog->has($package, $newest)) {
                $run->diffService ??= DiffServiceFactory::fromOptions($this->appRoot, $this->store, null, $this->compat, $run->catalog, $this->rc, $this->coreSource);
                $run->diffService->ensureSnapshot($package, $newest);
            }
            $snapshot = (string) file_get_contents($run->catalog->snapshotPath($package, $newest));
        } catch (\InvalidArgumentException | \RuntimeException) {
            return;
        }
        $places = count((new Checker())->check($package, $this->naming($run, $package), $snapshot, $snapshot, '{"items":[]}')['matched']);
        if ($places > 0) {
            $this->skipped[$package] = "not checked: used in $places places, but composer.json does not require it and " . ($installed === null ? 'it is not installed here' : "the installed version $installed is not known") . "; name the versions with --range=$package:<from>..<to>";
        }
    }

    /**
     * Magento core: checks the core packages the unmatched usages and requires name; returns the core range,
     * or null when core is on by default and its range cannot be resolved (the reason goes to coreStatus).
     */
    private function checkCore(CheckRun $run, ?string $coreFrom, ?string $coreTo, bool $byDefault): ?Range
    {
        try {
            $source = ($this->coreSource)();
            $coreRange = (new \CodeSurface\Core\CoreRangeResolver($source->versions(), $source->installedVersion()))->resolve($coreFrom, $coreTo);
        } catch (\InvalidArgumentException | \RuntimeException $e) {
            if (!$byDefault) {
                throw $e;
            }
            $this->coreStatus = ['ran' => false, 'reason' => $e->getMessage(), 'range' => null];
            return null;
        }
        $this->coreStatus = ['ran' => true, 'reason' => null, 'range' => "{$coreRange->from}..{$coreRange->to}", 'direction' => $coreRange->direction];
        $packages = self::corePackages(array_diff_key($run->raws, $run->matched), $run->requires());
        $this->prebuild($run, array_values(array_filter(array_map(static fn (string $p): Range => new Range($p, $coreRange->from, $coreRange->to, ''), $packages), fn (Range $r): bool => !$this->isCommerce($r))));
        foreach ($packages as $corePackage) {
            $r = new Range($corePackage, $coreRange->from, $coreRange->to, $coreRange->reason);
            try {
                if ($this->checkAndRecord($run, $r)) {
                    $run->ranges[] = $r;
                }
            } catch (\InvalidArgumentException $e) {
                // a package or framework part absent from one end of the range (added or removed by the release)
                $this->coreSkipped[$corePackage] = $e->getMessage();
            }
        }
        return $coreRange;
    }

    /** The to-versions of the run's packages, or the given snapshots, with the extension's own classes. @param array<string, string>|null $snapshots package => snapshot */
    private static function newVersion(CheckRun $run, ?array $snapshots = null): NewVersion
    {
        $new = new NewVersion();
        foreach ($snapshots ?? [] as $package => $json) {
            $new->add($json, $package);
        }
        foreach ($snapshots === null ? $run->runs : [] as [$range]) {
            $new->add((string) file_get_contents($run->catalog->snapshotPath($range->package, $range->to)), $range->package);
        }
        $new->addOwn(($run->ctx ?? throw new \LogicException('usages not extracted'))->service(\CodeSurface\Parse\Php\ClassIndex::class));
        return $new;
    }

    /** One chain index over every snapshot of the run. */
    private function mergedIndex(CheckRun $run): ChainIndex
    {
        $chain = new ChainIndex();
        foreach ($run->runs as [$range]) {
            $chain->add((string) file_get_contents($run->catalog->snapshotPath($range->package, $range->from)));
            $chain->add((string) file_get_contents($run->catalog->snapshotPath($range->package, $range->to)));
        }
        return $chain;
    }

    /**
     * Call chains and inherited members cross packages (Magento_Checkout's Session::getQuote() returns Magento_Quote's
     * Quote, whose getId() is declared in the framework's AbstractModel). With core checks on, the core packages a
     * chain or an inherited member still needs are added and checked like the others, in rounds, from the snapshots
     * alone, never from what the store holds. Returns the run's merged index.
     */
    private function expandForChains(CheckRun $run, ?Range $coreRange): ChainIndex
    {
        $chain = $this->mergedIndex($run);
        $this->addedForChains = [];
        $this->chainExpansion = null;
        if ($coreRange === null) {
            return $chain;
        }
        $maxRounds = $this->rc->chainRounds;
        $maxPackages = $this->rc->chainPackages;
        $tried = array_fill_keys([...$run->packages(), ...array_keys($this->coreSkipped)], true);
        $round = 0;
        $capHit = null;
        $unresolved = [];
        while (true) {
            $wanted = [];
            foreach (self::chainNeeds($run->raws, $chain, self::newVersion($run)) as $class => $count) {
                $p = \CodeSurface\Core\CorePackages::forClass($class);
                if ($p === null) {
                    continue;
                }
                if (isset($tried[$p])) {
                    continue;
                }
                $wanted[$p]['count'] = ($wanted[$p]['count'] ?? 0) + $count;
                $wanted[$p]['classes'][] = $class;
            }
            if ($wanted === []) {
                break;
            }
            // most-needed first, then by name: the same packages on every run
            uksort($wanted, static fn (string $a, string $b): int => $wanted[$b]['count'] <=> $wanted[$a]['count'] ?: strcmp($a, $b));
            if ($round >= $maxRounds) {
                $capHit = 'rounds';
                foreach ($wanted as $w) {
                    array_push($unresolved, ...$w['classes']);
                }
                break;
            }
            $round++;
            $budget = max(0, $maxPackages - count($this->addedForChains));
            if (count($wanted) > $budget) {
                $capHit = 'packages';
                foreach (array_slice($wanted, $budget, null, true) as $w) {
                    array_push($unresolved, ...$w['classes']);
                }
                $wanted = array_slice($wanted, 0, $budget, true);
            }
            $this->prebuild($run, array_values(array_filter(array_map(static fn (string $p): Range => new Range($p, $coreRange->from, $coreRange->to, ''), array_keys($wanted)), fn (Range $r): bool => !$this->isCommerce($r))));
            foreach ($wanted as $p => $w) {
                $tried[$p] = true;
                sort($w['classes'], SORT_STRING);
                $r = new Range($p, $coreRange->from, $coreRange->to, $coreRange->reason . '; added for chains and inherited members: ' . implode(', ', array_slice($w['classes'], 0, 5)) . (count($w['classes']) > 5 ? ', …' : ''));
                try {
                    if ($this->checkAndRecord($run, $r)) {
                        $run->ranges[] = $r;
                        $this->addedForChains[] = ['classes' => $w['classes'], 'package' => $p, 'round' => $round, 'usages' => $w['count']];
                    }
                } catch (\InvalidArgumentException $e) {
                    $this->coreSkipped[$p] = $e->getMessage();
                }
            }
            $chain = $this->mergedIndex($run);
            if ($capHit !== null) {
                break;
            }
        }
        $unresolved = array_values(array_unique($unresolved));
        sort($unresolved, SORT_STRING);
        $this->chainExpansion = ['cap_hit' => $capHit, 'max_packages' => $maxPackages, 'max_rounds' => $maxRounds, 'rounds' => $round, 'unresolved' => $unresolved];
        return $chain;
    }

    /** With more than one package, every package is checked again against the merged index. */
    private function recheckWithChains(CheckRun $run, ChainIndex $chain): void
    {
        if (count($run->runs) > 1) {
            $run->matched = [];
            $new = self::newVersion($run);
            foreach ($run->runs as $n => [$range, $diff]) {
                $result = (new Checker())->check($range->package, $run->rawsFor($range->package), (string) file_get_contents($run->catalog->snapshotPath($range->package, $range->from)),
                    (string) file_get_contents($run->catalog->snapshotPath($range->package, $range->to)), $diff, $chain, $new);
                $run->runs[$n][2] = $result;
                $run->matched += $result['matched'];
            }
        }
        $this->chain = $chain;
    }

    /** @return list<array{range: Range, dir: string, report: array<string, mixed>}> check.json and check.md per range */
    private function writeReports(CheckRun $run): array
    {
        $catalog = $run->catalog;
        $this->untypedList = $run->phpUsages->untyped ?? [];
        $unmatched = $this->unmatched($run, $run->raws, $run->matched, $run->checkedClasses, $run->ranges, $catalog, $run->ctx ?? throw new \LogicException('usages not extracted'), (array) ($run->composer['autoload']['psr-4'] ?? []), $run->requires());
        $out = [];
        $own = (new ExtensionFindings(($this->coreSource)(...)))->of($run);
        $vendorLog = \CodeSurface\Core\CoreVerificationLog::read($this->rc->dataDir);
        $code = new ChangedCode($run->resolver->for(...));
        $compat = new CompatModules($run->resolver->for(...));
        $new = self::newVersion($run);
        foreach ($run->runs as $n => [$range, $diff, $result]) {
            $layer = (array) (json_decode($diff, true)['coverage']['layer'] ?? []);
            $modules = $layer === [] ? [] : \CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->compatModules($layer));
            $result['findings'] = array_map(static fn (Finding $f): Finding => $modules !== [] && ($by = $compat->handles($f, $modules, $new)) !== null ? $f->handledBy($by) : $f, $result['findings']);
            $report = new CheckReport($run->name, $run->relPath, $run->commit, $range->package, $range->from, $range->to, hash('sha256', $diff));
            $report->findings = $result['findings'];
            $report->extensionFindings = $own[$n] ?? [];
            $report->deprecatedUses = $result['deprecated'];
            $report->usages = $result['usages'];
            $report->unmatchedUsages = $result['unmatched'];
            $report->notes = $result['notes'];
            $report->coverageUnresolved = json_decode($diff, true)['coverage']['unresolved'] ?? null;
            $report->coverageHint = $report->coverageUnresolved === null ? null : $this->compatHint($run, $report->coverageUnresolved);
            $report->unmatched = $unmatched;
            $report->code = $code->ofFindings($range, $result['findings'], $new);
            $report->codeToRead = $code->toRead($range, $result['resolved'], $result['findings'], self::places((string) file_get_contents($catalog->snapshotPath($range->package, $range->from))), $new);
            $without = $code->takeWithout();
            $report->codeMissing = $without === [] ? null : 'the sources of ' . implode(', ', $without) . ' are not here: the code was not compared';
            $report->addedForChains = $this->chainExpansion === null ? null : $this->addedForChains;
            $report->chainExpansion = $this->chainExpansion;
            $report->source = self::source($run->resolver, $range, $this->rc->dataDir);
            if (\CodeSurface\Core\CorePackages::isCore($range->package)) {
                $header = static fn (string $v): array => (array) (json_decode((string) file_get_contents($catalog->snapshotPath($range->package, $v)), true)['source'] ?? []);
                [$hf, $ht] = [$header($range->from), $header($range->to)];
                $report->core = [
                    'package_from' => $hf['package_version'] ?? null,
                    'package_to' => $ht['package_version'] ?? null,
                    'range_reason' => $range->reason,
                    // from this instance's vendor/ verification log (b9: snapshots carry no verification)
                    'verified_from' => ($vendorLog["{$range->package}@{$range->from}"]['result'] ?? null) === 'match' ? "vendor@{$range->from}" : 'unverified',
                    'verified_to' => ($vendorLog["{$range->package}@{$range->to}"]['result'] ?? null) === 'match' ? "vendor@{$range->to}" : 'unverified',
                ];
                // the installed release's vendor/ check: version differs or patched; never fails the check
                foreach ([$range->from, $range->to] as $v) {
                    $entry = $vendorLog["{$range->package}@$v"] ?? null;
                    if ($entry !== null && ($entry['result'] ?? '') !== 'match') {
                        $report->core['vendor'] = \CodeSurface\Core\CoreVerificationLog::describe($entry);
                    }
                }
            }
            $json = $report->encode();
            $dir = "{$this->reportRoot}/{$run->name}/{$range->package}/{$range->from}..{$range->to}";
            if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
                throw new \RuntimeException("Cannot create the report folder $dir");
            }
            $decoded = json_decode($json, true);
            file_put_contents("$dir/check.json", $json);
            file_put_contents("$dir/check.md", (new CheckMarkdown())->render($decoded));
            $out[] = ['range' => $range, 'dir' => $dir, 'report' => $decoded];
        }
        return $out;
    }

    /** @return array<string, array<string, mixed>> method key => where it is */
    private static function places(string $snapshot): array
    {
        $out = [];
        foreach (json_decode($snapshot, true)['items'] as $i) {
            if ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'method:') && ($i['attributes']['magic'] ?? false) !== true && isset($i['source'][0])) {
                $out[$i['key']] = $i['source'][0];
            }
        }
        return $out;
    }

    /** @var list<array{file: string, line: int, method: string, receiver: string}> */
    private array $untypedList = [];

    /** @var array<string, string> core packages a run could not check, with the reason */
    public array $coreSkipped = [];

    /** @var list<array{classes: list<string>, package: string, round: int, usages: int}> core packages added for chains and inherited members */
    public array $addedForChains = [];

    /** @var array{cap_hit: ?string, max_packages: int, max_rounds: int, rounds: int, unresolved: list<string>}|null */
    public ?array $chainExpansion = null;

    private ?ChainIndex $chain = null;

    /**
     * Why a structural usage did not resolve: `reason` (package-not-in-run, mixed-return, generated-class,
     * member-not-found, class-not-found), `stopped_at` (the method a chain could not call, else null) and `needs`
     * (classes no snapshot of the run has).
     *
     * @param list<string> $checked packages of the run
     * @return array{reason: string, stopped_at: ?string, needs: list<string>}
     */
    public static function structuralReason(RawUsage $r, ChainIndex $chain, array $checked): array
    {
        if ($r->how === 'chained-call') {
            [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
            $stop = $chain->walk($c, $m, $r->extra['then'] ?? [])['stop'];
            return $stop === null ? ['reason' => 'member-not-found', 'stopped_at' => null, 'needs' => []]
                : ['reason' => $stop['reason'], 'stopped_at' => $stop['method'], 'needs' => $stop['needs']];
        }
        $c = UnmatchedClassifier::targetClass($r);
        $member = str_contains($r->target, '::') && $r->how !== 'di-argument' ? explode('::', $r->target, 2)[1] : null;
        if (!$chain->known($c) && ChainIndex::generatedBase($c) !== null) {
            return ['reason' => 'generated-class', 'stopped_at' => $member, 'needs' => []];
        }
        if ($chain->known($c)) {
            $needs = $member === null ? [] : $chain->missing($c);
            return ['reason' => $needs === [] ? 'member-not-found' : 'package-not-in-run', 'stopped_at' => $member, 'needs' => $needs];
        }
        $p = \CodeSurface\Core\CorePackages::forClass($c);
        return $p !== null && !in_array($p, $checked, true)
            ? ['reason' => 'package-not-in-run', 'stopped_at' => $member, 'needs' => [$c]]
            : ['reason' => 'class-not-found', 'stopped_at' => $member, 'needs' => []];
    }

    /**
     * Classes the run's snapshots lack for a chain step or an inherited member: the receiver or an ancestor
     * where a member lookup would continue, with how many usages need each. Sorted by class name.
     *
     * @param array<int, RawUsage> $raws
     * @return array<string, int> class => usages
     */
    public static function chainNeeds(array $raws, ChainIndex $chain, ?NewVersion $new = null): array
    {
        $out = [];
        foreach ($raws as $r) {
            $needs = [];
            if ($r->how === 'chained-call') {
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                $stop = $chain->walk($c, $m, $r->extra['then'] ?? [])['stop'];
                $needs = $stop !== null && $stop['reason'] === 'package-not-in-run' ? $stop['needs'] : [];
            } elseif (in_array($r->how, ['inherited-call', 'instance-call', 'static-call'], true)) {
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                if ($chain->known($c) && $chain->member($c, $m, 'method') === [] && $chain->implementorMember($c, $m) === []) {
                    $needs = $chain->missing($c);
                }
            } elseif ($r->how === 'inherited-property') {
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                if ($chain->known($c) && $chain->member($c, $m, 'property') === []) {
                    $needs = $chain->missing($c);
                }
            } elseif (in_array($r->how, ['extends', 'plugin'], true) && $chain->known($r->target)) {
                // overridden methods declared by an ancestor outside the run
                foreach ($r->extra['methods'] ?? [] as $m) {
                    if ($chain->member($r->target, $m, 'method') === []) {
                        $needs = $chain->missing($r->target);
                        break;
                    }
                }
            }
            // a member that only the from-version has: the new version may inherit it from a package outside the run
            if ($new !== null && $needs === [] && in_array($r->how, ['inherited-call', 'instance-call', 'static-call', 'config-method', 'extends', 'plugin'], true)) {
                [$c, $m] = explode('::', $r->target, 2) + [1 => ''];
                foreach ($m === '' ? $r->extra['methods'] ?? [] : [$m] as $m) {
                    if ($chain->member($c, $m, 'method') !== [] && ($needs = $new->needsFor($c, $m)) !== []) {
                        break;
                    }
                }
            }
            foreach (array_unique($needs) as $class) {
                $out[$class] = ($out[$class] ?? 0) + 1;
            }
        }
        ksort($out, SORT_STRING);
        return $out;
    }

    /**
     * Core packages a check needs: modules and framework parts named by the usages no Hyvä package
     * resolved (classes, chains by their root class, template ids), plus the magento/module-* the extension requires.
     *
     * @param array<int, RawUsage> $left
     * @param list<string> $requires
     * @return list<string>
     */
    public static function corePackages(array $left, array $requires): array
    {
        $out = [];
        foreach ($left as $r) {
            $p = null;
            if (in_array($r->how, UnmatchedClassifier::CLASS_HOWS, true)) {
                $p = \CodeSurface\Core\CorePackages::forClass(UnmatchedClassifier::targetClass($r));
            } elseif (in_array($r->how, ['template-id', 'layout-template', 'template-override', 'acl-resource'], true) && str_contains($r->target, '::')) {
                $p = \CodeSurface\Core\CorePackages::moduleToPackage(explode('::', $r->target)[0]);
            }
            if ($p !== null) {
                $out[$p] = true;
            }
        }
        foreach ($requires as $req) {
            if (str_starts_with($req, 'magento/module-')) {
                $out[$req] = true;
            }
        }
        $out = array_keys($out);
        sort($out, SORT_STRING);
        return $out;
    }

    /**
     * Where the package's versions came from: the overall newest local tag, and for the lines of the range's ends
     * the newest local tag next to the remote's (from the last `doctor`/`clones list`, when known).
     *
     * @return array<string, mixed>
     */
    private static function source(SourceResolver $resolver, Range $range, ?string $dataDir): array
    {
        try {
            $src = $resolver->for($range->package);
            $tags = $src->tags();
        } catch (\RuntimeException) {
            return ['kind' => 'unknown', 'newest_tag' => null];
        }
        $kind = match (true) {
            $src instanceof \CodeSurface\Source\PublicRepositorySource => 'public',
            $src instanceof \CodeSurface\Source\SourcesRepoSource => 'sources-repo', // no clone in this instance
            $src instanceof \CodeSurface\Source\SurfacesSource => 'surfaces-repo', // nor a sources repo
            default => 'clone',
        };
        $cached = $src instanceof \CodeSurface\Source\ClonePathSource
            ? \CodeSurface\Source\CloneTags::cached($dataDir, $src->clone) : null;
        if ($src instanceof \CodeSurface\Source\ClonePathSource) {
            $info = \CodeSurface\Source\CloneTags::sourceInfo($kind, $src->cloneTags(), $cached === null ? null : (array) $cached['tags'], $cached === null ? null : $cached['checked_at'], $range->from, $range->to);
            // Ends of the range the clone lacks, read from the sources repo
            $fallback = array_values(array_unique(array_filter([$range->from, $range->to], static fn (string $v): bool => $src->fromFallback($v))));
            return $fallback === [] ? $info : $info + [$src->fallback instanceof \CodeSurface\Source\SurfacesSource ? 'surfaces_repo_versions' : 'sources_repo_versions' => $fallback];
        }
        return \CodeSurface\Source\CloneTags::sourceInfo($kind, $tags, $kind === 'public' ? $tags : null, null, $range->from, $range->to);
    }

    /** @return array<string, string> package => installed version (vendor/composer/installed.json), empty without one */
    public static function installedVersions(?string $appRoot): array
    {
        $file = $appRoot === null ? null : $appRoot . '/vendor/composer/installed.json';
        $data = $file !== null && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $out = [];
        foreach ((array) (is_array($data) ? ($data['packages'] ?? $data) : []) as $p) {
            if (is_array($p) && isset($p['name'], $p['version'])) {
                $out[(string) $p['name']] = (string) $p['version'];
            }
        }
        return $out;
    }

    /**
     * Usages no checked package resolved, counted once for the run and grouped.
     *
     * @param list<RawUsage> $raws
     * @param array<int, true> $matched
     * @param array<string, string> $checkedClasses lower FQCN => FQCN
     * @param list<Range> $ranges
     * @param array<string, string|list<string>> $psr4
     * @param list<string> $required packages the extension requires; they are tried first
     * @return array<string, mixed>
     */
    private function unmatched(CheckRun $run, array $raws, array $matched, array $checkedClasses, array $ranges, StoreCatalog $catalog, \CodeSurface\Extractor\ExtractionContext $ctx, array $psr4, array $required): array
    {
        $checked = array_values(array_unique(array_map(static fn (Range $r): string => $r->package, $ranges)));
        sort($checked, SORT_STRING);
        $left = array_diff_key($raws, $matched);
        $groups = [];
        // Hyvä packages this run did not check, resolved against the snapshot of their installed version: the code the
        // shop runs. (Until 2026-12-21 the newest snapshot in the store, which depended on what else had been built and,
        // with the surfaces repos, saw every version: shop-paypal-ppcp's fastlane reports differed repo vs local.)
        $known = \CodeSurface\Package\KnownPackages::all();
        usort($known, static fn (string $a, string $b): int => (int) !in_array($a, $required, true) <=> (int) !in_array($b, $required, true) ?: strcmp($a, $b));
        $installed = self::installedVersions($this->appRoot);
        foreach ($known as $package) {
            $version = $installed[$package] ?? null;
            if ($left === [] || in_array($package, $checked, true) || $version === null || \CodeSurface\Version\VersionOrder::normalize($version) === null) {
                continue;
            }
            try {
                if (!$catalog->has($package, $version)) {
                    $run->diffService ??= DiffServiceFactory::fromOptions($this->appRoot, $this->store, null, $this->compat, $catalog, $this->rc, $this->coreSource);
                    $run->diffService->ensureSnapshot($package, $version);
                }
            } catch (\RuntimeException) {
            }
            if (!$catalog->has($package, $version)) {
                continue; // no source for the installed version: its usages stay with the classifier
            }
            $snap = (string) file_get_contents($catalog->snapshotPath($package, $version));
            $hit = (new Checker())->check($package, array_intersect_key($run->rawsFor($package), $left), $snap, $snap, '{"items":[]}')['matched'];
            foreach (array_keys($hit) as $n) {
                $groups[$n] = "hyva-unchecked:$package";
            }
            $left = array_diff_key($left, $hit);
        }
        $namespaces = [];
        foreach ($checkedClasses as $c) {
            $parts = explode('\\', $c);
            if (count($parts) > 2) {
                $namespaces[$parts[0] . '\\' . $parts[1] . '\\'] = true;
            }
        }
        $classifier = new UnmatchedClassifier(
            array_map(static fn (string $ns): string => rtrim($ns, '\\') . '\\', array_keys($psr4)),
            array_map(static fn (array $m): string => $m['name'], $ctx->tree->metadata->modules),
            array_fill_keys(array_keys($checkedClasses), true),
            array_keys($namespaces),
            $raws,
        );
        $why = [];
        $chain = $this->chain ?? new ChainIndex();
        foreach ($left as $n => $r) {
            $groups[$n] = $classifier->group($r);
            if ($groups[$n] === 'structural') {
                // why a checked package's class did not resolve; a value without a static type is its own group
                $why[$n] = self::structuralReason($r, $chain, $checked);
                if ($why[$n]['reason'] === 'mixed-return') {
                    $groups[$n] = 'mixed-return';
                }
            }
        }
        ksort($groups);
        $counts = array_count_values($groups);
        ksort($counts, SORT_STRING);
        $actionable = [];
        foreach ($groups as $n => $g) {
            if ($g === 'structural' || $g === 'mixed-return' || str_starts_with($g, 'hyva-unchecked:')) {
                $r = $raws[$n];
                $actionable[] = ['file' => $r->file, 'group' => $g, 'how' => $r->how, 'line' => $r->line, 'target' => $r->target] + ($why[$n] ?? []);
            }
        }
        usort($actionable, static fn (array $a, array $b): int => strcmp($a['group'], $b['group']) ?: strcmp($a['file'], $b['file']) ?: $a['line'] <=> $b['line'] ?: strcmp($a['how'] . $a['target'], $b['how'] . $b['target']));
        $reasons = array_count_values(array_map(static fn (array $w): string => $w['reason'], $why));
        ksort($reasons, SORT_STRING);
        return [
            'actionable' => $actionable,
            'checked_packages' => $checked,
            'groups' => $counts,
            'reasons' => $reasons,
            'total' => count($groups),
            'untyped_calls' => $ctx->diagnostics->get('untyped_calls'),
            'untyped_list' => $this->untypedList,
        ];
    }
}
