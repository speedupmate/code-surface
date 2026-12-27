<?php

declare(strict_types=1);

namespace CodeSurface\Mcp;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Build\BuildPipeline;
use CodeSurface\Check\CheckService;
use CodeSurface\App\AppContext;
use CodeSurface\App\DiffServiceFactory;
use CodeSurface\Core\CorePackages;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;

/**
 * The MCP tools. Answers are small: every list is filtered and paged.
 */
final class Tools
{
    private const MAX_LIMIT = 200;
    private StoreCatalog $catalog;

    /** Builds the core source once, when a core package is needed. */
    private readonly \Closure $coreSource;

    /**
     * @param int $answerBudget answer size the check tool aims to stay under (bytes of compact JSON)
     * @param \CodeSurface\Core\CoreSource|null $core core source to use (tests); default: from the configuration
     */
    public function __construct(
        private readonly ?string $appRoot,
        private readonly string $store,
        private readonly string $checks,
        private readonly \CodeSurface\Runtime\RuntimeConfig $rc,
        private readonly int $answerBudget = self::ANSWER_BUDGET,
        private readonly ?\CodeSurface\Core\CoreSource $core = null,
    ) {
        $this->catalog = DiffServiceFactory::catalog($store, $rc);
        $this->coreSource = DiffServiceFactory::coreSource($rc, $core);
    }

    /** @return list<array<string, mixed>> */
    public function definitions(): array
    {
        $page = ['offset' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT]];
        $pkg = ['type' => 'string', 'description' => 'Composer name, e.g. ' . implode(', ', \CodeSurface\Check\RangeResolver::all())];
        $kind = ['type' => 'string', 'enum' => \CodeSurface\Snapshot\Kind::ids()];
        $sev = ['type' => 'string', 'enum' => ['breaking', 'possibly-breaking', 'additive']];
        $ver = ['type' => 'string', 'description' => 'A tag (3.0.2) or a short version (3.0, 1.3, 3): the newest stable tag of that line'];
        $query = ['type' => 'string', 'description' => 'Words that must all occur in the item key (case-insensitive), e.g. "place order"'];
        return [
            ['name' => 'list_versions', 'description' => 'Packages, snapshot versions and diffs in the store (current generation); with_tags adds the versions the source has. Without a package, Magento core is summed up: its releases and the number of packages.',
                'inputSchema' => ['type' => 'object', 'properties' => ['package' => $pkg, 'with_tags' => ['type' => 'boolean']]]],
            ['name' => 'get_surface', 'description' => 'What a version of a package contains: classes, signatures, events, plugins, layout, templates, database tables and columns, settings, routes, REST endpoints, GraphQL, cron jobs, permissions, message queues, with file and line; filtered by kind and words, paged. Without package: all packages of a Magento or Mage-OS release, to find which module has something (needs query). Works without the code of that version. Attributes that are null, empty or off are left out.',
                'inputSchema' => ['type' => 'object', 'required' => ['version'], 'properties' => ['package' => ['description' => $pkg['description'] . '; leave out to search all packages of a release'] + $pkg, 'version' => ['description' => $ver['description'] . '; without package a release: 2.4.9, 2.4.8-p5, mageos-4.2.0'] + $ver, 'kind' => $kind, 'query' => $query] + $page]],
            ['name' => 'diff', 'description' => 'What changed between two versions of a package: items with change, severity, rules, coverage verdict (compat layer for Magewire 1 to 3) and upgrade-note anchors. Built if missing. Filtered and paged.',
                'inputSchema' => ['type' => 'object', 'required' => ['package', 'from', 'to'], 'properties' => ['package' => $pkg, 'from' => $ver, 'to' => $ver, 'kind' => $kind, 'severity' => $sev, 'change' => ['type' => 'string', 'enum' => ['added', 'removed', 'changed']], 'query' => $query,
                    'notes' => ['type' => 'boolean', 'description' => 'Also list the documented-only entries (vendor notes with no matching diff item)'],
                    'shared_notes' => ['type' => 'boolean', 'description' => 'Include documented-only entries of upgrade notes shared with other packages (hidden by default)']] + $page]],
            ['name' => 'check_extension', 'description' => 'Check an extension or theme folder of this instance against the changes of the packages it requires (range from its composer.json, or from/to), and of the Magento core modules it uses (installed release to the newest of its line; core: false to skip). Findings with extension file:line, change, severity for that usage, coverage and doc anchors; core.ran says whether core was checked.',
                'inputSchema' => ['type' => 'object', 'required' => ['path'], 'properties' => ['path' => ['type' => 'string', 'description' => 'Extension or theme folder, absolute or relative to the root of the Magento codebase; it can be any folder inside the codebase (a theme: also the templates it overrides whose original changed)'], 'package' => $pkg, 'from' => ['description' => 'Start of the main package range (tag or short version, e.g. 1.3); default from composer.json'] + $ver, 'to' => ['description' => 'End of the main package range (tag or short version, e.g. 3.0)'] + $ver, 'severity' => $sev,
                    'ranges' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Versions per package, each as <package>:<from>..<to>; also for packages composer.json does not require. Not together with package'],
                    'core' => ['type' => 'boolean', 'description' => 'Check the Magento core packages the extension uses too (default true; false to skip): core range from the installed release to the newest release of its line. The answer\'s core.ran says whether core was checked, and core.reason why not'],
                    'core_from' => ['type' => 'string', 'description' => 'Core range start (default: installed Magento release)'],
                    'core_to' => ['type' => 'string', 'description' => 'Core range end (default: newest release of the same line, security releases included; e.g. 2.4.9 or 2.4)'],
                    'core_severity' => ['type' => 'string', 'enum' => ['default', 'all'], 'description' => 'Core findings: breaking and possibly-breaking (default) or all'],
                    'core_offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Offset into each module\'s core findings'],
                    'core_limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_LIMIT, 'description' => 'Core findings per module (default 20)'],
                    'unmatched_offset' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Offset into the actionable unmatched usages (default 0)'],
                    'unmatched_limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_LIMIT, 'description' => 'How many actionable unmatched usages to return (default 20); counts per group are always returned, full lists are in check.json']] + $page]],
            ['name' => 'list_checks', 'description' => 'Check reports of this instance (Compatibility panel): extension, package, range, counts, checked_at, and stale when the diff it was made from changed or is missing.',
                'inputSchema' => ['type' => 'object', 'properties' => ['extension' => ['type' => 'string', 'description' => 'Extension folder, relative to the root of the Magento codebase'], 'package' => $pkg] + $page]],
            ['name' => 'compare_releases', 'description' => 'Compare two releases of Magento or Mage-OS (e.g. from 2.4.9 to mageos-4.2.0): which core packages differ and how (core diff format), one package\'s changed items (package), or which of an extension\'s core touchpoints differ (extension). Says which Magento release a Mage-OS release is based on and how that is known. Never builds core: missing snapshots are named with the CLI command.',
                'inputSchema' => ['type' => 'object', 'required' => ['from', 'to'], 'properties' => [
                    'from' => ['type' => 'string', 'description' => 'A release: 2.4.9, 2.4.8-p5, mageos-4.2.0, or short 2.4 / mageos-4.2'],
                    'to' => ['type' => 'string', 'description' => 'A release, as from'],
                    'package' => ['type' => 'string', 'description' => 'One Magento store package, e.g. magento/module-quote or magento/framework.app: its changed items, paged'],
                    'extension' => ['type' => 'string', 'description' => 'Extension folder relative to the application root: which of its Magento core touchpoints differ'],
                    'map' => ['type' => 'boolean', 'description' => 'Also return the Mage-OS ↔ Magento package map (counts, additions, name rule)'],
                    'severity' => $sev, 'kind' => $kind, 'query' => $query] + $page]],
            ['name' => 'search_changes', 'description' => 'Search diff items of all diffs in the store (current generation). The query is split into words; an item matches when its key contains every word (case-insensitive), so "place order" finds placeOrder.',
                'inputSchema' => ['type' => 'object', 'required' => ['query'], 'properties' => ['query' => $query, 'package' => $pkg, 'kind' => $kind, 'severity' => $sev, 'limit' => $page['limit']]]],
            ['name' => 'search_codebases', 'description' => 'Which of the indexed codebases use or declare something, without having their code: a class, method, event, plugin, template, layout block, database table or column, setting, route, REST endpoint, GraphQL type or field, cron job, permission, queue topic, browser event, Composer package. Names every codebase with a match, with places. Without a query: the codebases with commit and packages.',
                'inputSchema' => ['type' => 'object', 'properties' => [
                    'query' => ['type' => 'string', 'description' => 'Words a line must all contain, in any case: "plugin CartManagementInterface", "extends AbstractMethod", "column: quote", "sales_order_place_after"'],
                    'in' => ['type' => 'string', 'description' => 'uses (what a codebase uses), offers (what it declares), check (what breaks for it in the version ranges it was checked with), or several with commas; default uses,offers'],
                    'codebase' => ['type' => 'string', 'description' => 'Only codebases whose name contains this'],
                    'limit' => ['type' => 'integer', 'minimum' => 0, 'maximum' => self::MAX_LIMIT, 'description' => 'Lines shown per codebase (default 5); all are counted']]]],
        ];
    }

    public function has(string $name): bool
    {
        return in_array($name, array_column($this->definitions(), 'name'), true);
    }

    /** @param array<string, mixed> $a */
    public function call(string $name, array $a): array
    {
        return match ($name) {
            'list_versions' => $this->listVersions($a),
            'get_surface' => $this->surface($a),
            'diff' => $this->diff($a),
            'check_extension' => $this->check($a),
            'search_changes' => $this->search($a),
            'list_checks' => $this->listChecks($a),
            'compare_releases' => $this->compare($a),
            'search_codebases' => $this->codebases($a),
        };
    }

    /** Said with every surface: what an empty answer does not mean, and what has to be read in the code */
    private const LIMITS = 'The index has names, signatures and places, not what a method does inside: for that, read the file in that version. Not in it: CSS, tests.';

    /** The indexes of codebases in the private surfaces repo. */
    private function codebases(array $a): array
    {
        $repo = new \CodeSurface\Codebase\CodebaseRepo($this->rc->surfacesRepoPrivate);
        $names = $repo->names();
        if ($names === []) {
            throw new \InvalidArgumentException('No codebase is indexed here (`codebase index <Git repository>` adds one).');
        }
        $words = self::words($a['query'] ?? null);
        $only = isset($a['codebase']) ? self::req($a, 'codebase') : null;
        if ($words === null) {
            $rows = [];
            foreach ($names as $n) {
                if ($only === null || str_contains($n, strtolower($only))) {
                    $m = $repo->manifest($n);
                    $rows[] = ['codebase' => $n, 'commit' => substr((string) $m['commit'], 0, 12), 'committed' => $m['committed'], 'packages' => $m['packages'], 'checked' => $m['checked']]
                        + (isset($m['not_checked']) ? ['not_checked' => $m['not_checked']] : []);
                }
            }
            return self::page($rows, $a);
        }
        $files = \CodeSurface\Cli\CodebaseCommand::files((string) ($a['in'] ?? 'uses,offers'));
        $limit = min(self::MAX_LIMIT, max(0, (int) ($a['limit'] ?? 5)));
        for (;; $limit = intdiv($limit, 2)) {
            $r = $repo->find($words, $files, $only, $limit);
            $answer = ['searched' => $r['searched'], 'with_match' => count($r['codebases']), 'lines' => $r['total'], 'codebases' => $r['codebases']] + (isset($r['words']) ? ['lines_per_word' => $r['words']] : []) + ['limits' => \CodeSurface\Codebase\CodebaseRepo::LIMITS];
            // every codebase stays named; only the lines shown get fewer
            if ($limit === 0 || strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)) <= $this->answerBudget) {
                return $answer;
            }
        }
    }

    /** Two releases of any distribution; MCP never builds core. */
    private function compare(array $a): array
    {
        $compare = new \CodeSurface\Compare\ReleaseCompare($this->rc, $this->appRoot, $this->store, false, $this->catalog);
        $rc = $this->rc;
        $maps = static function (array $c) use ($a, $rc): array {
            if (empty($a['map'])) {
                return [];
            }
            $out = [];
            foreach (\CodeSurface\Cli\CompareCommand::maps($rc, $c) as $r => $m) {
                $out[$r] = ['base_release' => $m['base_release'], 'base_from' => $m['base_from'], 'base_check' => $m['base_check'], 'name_rule' => $m['name_rule'], 'mapped' => count($m['map']), 'additions' => $m['additions']];
            }
            return ['maps' => $out];
        };
        if (isset($a['extension'])) {
            $path = self::req($a, 'extension');
            $abs = realpath(str_starts_with($path, '/') ? $path : ($this->appRoot ?? '') . '/' . $path);
            if ($abs === false || $this->appRoot === null || !Paths::isInside($abs, $this->appRoot)) {
                throw new \InvalidArgumentException("The extension folder must be inside this instance's application root: $path");
            }
            $c = $compare->header(self::req($a, 'from'), self::req($a, 'to'));
            $tp = \CodeSurface\Compare\ExtensionTouchpoints::of($this->rc, $this->appRoot, $this->store, $this->checks, $abs, $c['from']['release'], $c['to']['release'], false);
            $items = [];
            foreach ($tp['packages'] as $p) {
                foreach ($p['items'] as $i) {
                    if (!isset($a['severity']) || $i['severity'] === $a['severity']) {
                        $items[] = ['package' => $p['package']] + $i;
                    }
                }
            }
            return $c + ['ran' => $tp['ran']] + ($tp['ran'] ? [] : ['reason' => $tp['reason'], 'warm' => $tp['warm']])
                + ['packages' => array_map(static fn (array $p): array => ['package' => $p['package'], 'findings' => $p['findings'], 'by_severity' => $p['by_severity'], 'report' => $p['report']], $tp['packages'])]
                + $maps($c) + self::page($items, $a);
        }
        $package = isset($a['package']) ? self::req($a, 'package') : null;
        $c = $compare->compare(self::req($a, 'from'), self::req($a, 'to'), $package);
        $head = ['from' => $c['from'], 'to' => $c['to'], 'relation' => $c['relation'], 'totals' => $c['totals']]
            + ($c['missing'] === [] ? [] : ['missing' => $c['missing'], 'command' => $c['command']]) + ($c['unavailable'] === [] ? [] : ['unavailable' => $c['unavailable']]) + $maps($c);
        if ($package !== null) {
            if ($c['packages'] === []) {
                return $head;
            }
            $d = $c['packages'][0]['document'];
            $q = self::words($a['query'] ?? null);
            $items = array_values(array_filter($d['items'], static fn (array $i): bool => (!isset($a['kind']) || $i['kind'] === $a['kind'])
                && (!isset($a['severity']) || $i['severity'] === $a['severity']) && self::matches($i['key'], $q)));
            return $head + ['package' => $package, 'counts' => $d['counts']] + self::page(array_map(self::item(...), $items), $a);
        }
        $rows = array_values(array_filter($c['packages'], static fn (array $r): bool => $r['items'] > 0));
        return $head + ['only_from' => $c['only_from'], 'only_to' => $c['only_to'], 'additions' => $c['additions']]
            + self::page(array_map(static fn (array $r): array => ['package' => $r['package'], 'items' => $r['items'], 'by_severity' => $r['by_severity']], $rows), $a);
    }

    private function listVersions(array $a): array
    {
        $out = [];
        $core = [];
        foreach ($this->packagesOf($a) as $p) {
            if (!isset($a['package']) && CorePackages::isCore($p)) {
                // hundreds of packages with the same releases: named by release, not one by one
                $core[$p] = $this->catalog->versions($p);
                continue;
            }
            $diffs = [];
            $dir = rtrim($this->store, '/') . '/b' . BuilderVersion::CURRENT . "/$p/diffs";
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $d) {
                if (str_contains($d, '..') && is_file("$dir/$d/diff.json")) {
                    $diffs[] = $d;
                }
            }
            $entry = ['package' => $p, 'snapshots' => $this->catalog->versions($p), 'diffs' => $diffs];
            if (!empty($a['with_tags'])) {
                $entry['tags'] = $this->resolver()->for($p)->tags();
            }
            $out[] = $entry;
        }
        $rc = $this->rc;
        $docsCommit = $rc->docs !== null && is_dir($rc->docs . '/.git') ? (new \CodeSurface\Source\GitReader($rc->docs))->tryRun('rev-parse', 'HEAD') : null;
        return ['generation' => BuilderVersion::CURRENT, 'runtime' => [
            'mode' => $rc->devClone ? 'dev-clone' : 'toolset', 'app_root' => $this->appRoot, 'data_dir' => $rc->dataDir, 'store' => $this->store, 'checks' => $this->checks,
            'notes' => $docsCommit !== null ? trim($docsCommit) : 'missing', 'clones' => $rc->clones,
        ], 'packages' => $out] + ($core === [] ? [] : ['core' => ['packages' => count($core), 'releases' => self::releases($core),
            'note' => 'Magento and Mage-OS packages are not listed one by one; give a package (magento/module-sales, or magento/framework.mail for a part of the framework) to see its snapshots and diffs.']]);
    }

    /** @param array<string, list<string>> $versions @return list<string> */
    private static function releases(array $versions): array
    {
        $all = array_values(array_unique(array_merge(...array_values($versions))));
        usort($all, strnatcmp(...));
        return $all;
    }

    private function surface(array $a): array
    {
        if (!isset($a['package'])) {
            return $this->release($a);
        }
        $p = self::req($a, 'package');
        [$v, $note] = $this->version($p, self::req($a, 'version'));
        if (!$this->catalog->has($p, $v)) {
            try {
                (new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource($this->appRoot), new StoreLayout($this->store), PackageConfig::load(), BuilderVersion::CURRENT, $this->rc->dataDir,
                    DiffServiceFactory::lock($this->store, BuilderVersion::CURRENT, $this->rc)))->build($p, $v, $this->resolver()->for($p));
            } catch (\CodeSurface\Snapshot\SnapshotExists) {
                // built by another process meanwhile
            }
        }
        $s = json_decode((string) file_get_contents($this->catalog->snapshotPath($p, $v)), true);
        $q = self::words($a['query'] ?? null);
        $items = array_values(array_filter($s['items'], static fn (array $i): bool => (!isset($a['kind']) || $i['kind'] === $a['kind']) && self::matches($i['key'], $q)));
        return ['package' => $p, 'version' => $v] + ($note !== null ? ['resolved' => [$note]] : []) + ['counts' => array_filter($s['counts'])]
            + self::page(array_map(self::surfaceItem(...), $items), $a) + ['limits' => self::LIMITS];
    }

    /** An item without the attributes that say nothing (null, an empty list, a flag that is off), so an answer has room for more items. */
    private static function surfaceItem(array $i): array
    {
        $short = static function (array $a) use (&$short): array {
            $out = [];
            foreach ($a as $k => $v) {
                $v = is_array($v) ? $short($v) : $v;
                if ($v !== null && $v !== [] && ($v !== false || $k === 'nullable')) {
                    $out[$k] = $v;
                }
            }
            return array_is_list($a) ? array_values($out) : $out;
        };
        return ['kind' => $i['kind'], 'key' => $i['key']] + (($a = $short($i['attributes'])) === [] ? [] : ['attributes' => $a]) + ['location' => $i['source'][0]['path'] . ':' . $i['source'][0]['line']];
    }

    /** Items of every package of a release whose key has the words. Only ready snapshots; what has none is named. */
    private function release(array $a): array
    {
        $words = self::words($a['query'] ?? null) ?? throw new \InvalidArgumentException('Without package a query is needed: words the item key must contain');
        $core = \CodeSurface\Core\CoreSources::forRuntime($this->rc, false, false);
        $release = (new \CodeSurface\Core\CoreRangeResolver($core, null))->releaseOf(self::req($a, 'version'), 'version');
        $items = [];
        $without = [];
        foreach ($core->storePackages($release) as $p) {
            if (!$this->catalog->has($p, $release)) {
                $without[] = $p;
                continue;
            }
            $json = (string) file_get_contents($this->catalog->snapshotPath($p, $release));
            foreach ($words as $w) {
                if (stripos($json, substr((string) json_encode($w, JSON_UNESCAPED_SLASHES), 1, -1)) === false) {
                    continue 2;
                }
            }
            foreach (json_decode($json, true)['items'] as $i) {
                if ((!isset($a['kind']) || $i['kind'] === $a['kind']) && self::matches($i['key'], $words)) {
                    $items[] = ['package' => $p] + self::surfaceItem($i);
                }
            }
        }
        return ['version' => $release] + self::page($items, $a) + ($without === [] ? [] : ['packages_without_data' => $without]) + ['limits' => self::LIMITS];
    }

    private function diff(array $a): array
    {
        $p = self::req($a, 'package');
        [$f, $fNote] = $this->version($p, self::req($a, 'from'));
        [$t, $tNote] = $this->version($p, self::req($a, 'to'));
        $resolved = array_values(array_filter([$fNote, $tNote]));
        $file = $this->catalog->diffDir($p, $f, $t) . '/diff.json';
        if (!is_file($file)) {
            DiffServiceFactory::fromOptions($this->appRoot, $this->store, null, null, $this->catalog, $this->rc, $this->coreSource)->ensure($p, $f, $t);
        }
        $d = json_decode((string) file_get_contents($file), true);
        $q = self::words($a['query'] ?? null);
        $items = array_values(array_filter($d['items'], static fn (array $i): bool => (!isset($a['kind']) || $i['kind'] === $a['kind'])
            && (!isset($a['severity']) || $i['severity'] === $a['severity']) && (!isset($a['change']) || $i['change'] === $a['change'])
            && self::matches($i['key'], $q)));
        $sharedNotes = !empty($a['shared_notes']);
        $dOnly = array_values(array_filter($d['docs']['documented_only'] ?? [], static fn (array $o): bool => $sharedNotes || !($o['shared'] ?? false)));
        return [
            'package' => $p, 'from' => $f, 'to' => $t] + ($resolved !== [] ? ['resolved' => $resolved] : []) + ['counts' => $d['counts'], 'coverage' => $d['coverage'],
            'requires' => array_map(static fn (array $r): array => array_intersect_key($r, array_flip(['package', 'before', 'after', 'severity', 'rule'])), $d['package']['requires']),
            'documented_only' => count($dOnly),
            'documented_only_shared_hidden' => $sharedNotes ? 0 : count($d['docs']['documented_only'] ?? []) - count($dOnly),
        ] + (!empty($a['notes']) ? ['notes' => $dOnly] : []) + self::page(array_map(self::item(...), $items), $a);
    }

    private function check(array $a): array
    {
        $path = self::req($a, 'path');
        $abs = realpath(str_starts_with($path, '/') ? $path : ($this->appRoot ?? '') . '/' . $path);
        if ($abs === false || $this->appRoot === null || !Paths::isInside($abs, $this->appRoot)) {
            throw new \InvalidArgumentException("The extension folder must be inside this instance's application root: $path");
        }
        // core is on by default; core: false skips it. Only an explicit request fails on an unresolvable core range
        $core = ($a['core'] ?? true) !== false;
        $byDefault = !array_key_exists('core', $a) && !isset($a['core_from']) && !isset($a['core_to']);
        // MCP never builds core: a cold core build takes minutes; the answer names the warm command instead
        $service = new CheckService($this->rc, $this->appRoot, $this->store, $this->checks, null, $this->core, false);
        $results = $service->run($abs, $a['package'] ?? null, $a['from'] ?? null, $a['to'] ?? null, $core, $a['core_from'] ?? null, $a['core_to'] ?? null, $byDefault, false, \CodeSurface\Check\RangeResolver::parse(array_values(array_filter((array) ($a['ranges'] ?? []), is_string(...)))));
        $coreStatus = $service->coreStatus;
        $busy = $service->busy;
        $skipped = $service->skipped;
        if ($results === []) {
            $requires = array_keys((array) (json_decode((string) @file_get_contents("$abs/composer.json"), true)['require'] ?? []));
            $checkable = array_values(array_intersect(\CodeSurface\Check\RangeResolver::all(), $requires));
            throw new \InvalidArgumentException('Nothing to check: ' . (isset($a['package']) && !in_array($a['package'], $checkable, true)
                ? "the extension does not require {$a['package']}"
                : 'no package the extension requires has two versions to compare') . '. Checkable packages it requires: ' . (implode(', ', $checkable) ?: 'none') . '.'
                . ($skipped === [] ? '' : ' ' . implode('; ', array_map(static fn (string $p, string $why): string => "$p: $why", array_keys($skipped), $skipped)) . '.')
                . ($coreStatus['ran'] ? '' : ' Magento core: not checked: ' . $coreStatus['reason']));
        }
        // answers must fit a chat (gate in shop-paypal: 65 KB spilled to a file): a summary first, small pages, and a
        // byte budget that halves the pages until the answer fits; full lists stay in check.json / check.md
        $core = $coreStatus['ran'];
        $limits = ['checks' => (int) ($a['limit'] ?? ($core ? 10 : 50)), 'core' => (int) ($a['core_limit'] ?? ($core ? 5 : 20)), 'actionable' => (int) ($a['unmatched_limit'] ?? 20)];
        $trimmed = false;
        do {
            $answer = $this->checkAnswer($path, $results, $a, $limits, $coreStatus) + ($busy === [] ? [] : ['busy' => $busy]) + ($service->newer === [] ? [] : ['newer_release' => $service->newer]) + ($skipped === [] ? [] : ['skipped' => $skipped]);
            $size = strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
            if ($size <= $this->answerBudget || max($limits) <= 1) {
                break;
            }
            $trimmed = true;
            $limits = array_map(static fn (int $l): int => max(1, intdiv($l, 2)), $limits);
        } while (true);
        if ($trimmed) {
            $answer['note'] = sprintf('Pages shortened to fit %d KB (findings per check %d, per core module %d). Page with offset/limit and core_offset/core_limit, or read report_json of each check.', intdiv($this->answerBudget, 1000), $limits['checks'], $limits['core']);
        }
        return $answer;
    }

    /** Answer size the check tool aims to stay under (bytes of compact JSON). */
    public const ANSWER_BUDGET = 25000;

    /**
     * @param list<array{range: \CodeSurface\Check\Range, dir: string, report: array<string, mixed>}> $results
     * @param array<string, mixed> $a
     * @param array{checks: int, core: int, actionable: int} $limits
     * @param array{ran: bool, reason: ?string, range: ?string, direction?: ?string, warm?: string, source?: string, commerce_skipped?: list<string>} $coreStatus
     * @return array<string, mixed>
     */
    private function checkAnswer(string $path, array $results, array $a, array $limits, array $coreStatus): array
    {
        $out = [];
        $core = [];
        $summary = [];
        foreach ($results as $r) {
            $sev = $r['report']['counts']['by_severity'];
            $added = in_array($r['range']->package, array_column($r['report']['added_for_chains'] ?? [], 'package'), true);
            $summary[] = ['package' => $r['range']->package, 'range' => "{$r['range']->from}..{$r['range']->to}", 'breaking' => $sev['breaking'], 'possibly' => $sev['possibly-breaking'], 'additive' => $sev['additive']]
                + ($added ? ['added_for_chains' => true] : []);
            if (isset($r['report']['core'])) {
                $core[] = $r;
                continue;
            }
            $findings = array_values(array_filter($r['report']['findings'], static fn (array $x): bool => !isset($a['severity']) || $x['severity'] === $a['severity']));
            $out[] = ['package' => $r['range']->package, 'from' => $r['range']->from, 'to' => $r['range']->to, 'range_reason' => $r['range']->reason, 'source' => array_intersect_key($r['report']['source'] ?? [], array_flip(['newest_tag', 'lines', 'behind_remote'])), 'counts' => array_diff_key($r['report']['counts'], ['unmatched_usages' => 0]),
                'report' => $r['dir'] . '/check.md', 'report_json' => $r['dir'] . '/check.json', 'notes' => $r['report']['notes'],
                ] + self::extensionFindings($r['report']) + (isset($r['report']['coverage_unresolved']) ? ['coverage_unresolved' => $r['report']['coverage_unresolved'], 'coverage_unresolved_hint' => $r['report']['coverage_unresolved_hint'] ?? null] : []) + [
                ] + self::page(array_map(self::compactFinding(...), $findings), ['offset' => $a['offset'] ?? 0, 'limit' => $limits['checks']]);
        }
        // unmatched usages are counted once for the whole run (the same in every report): one summary
        $first = $results[0];
        $unmatched = isset($first['report']['unmatched']) ? self::unmatchedSummary($first['report']['unmatched'], ['unmatched_limit' => $limits['actionable']] + $a, $first['dir'] . '/check.json') : null;
        return ['extension' => $path, 'summary' => $summary, 'unmatched' => $unmatched, 'checks' => $out] + self::codeToRead($results) + self::deprecatedUses($results)
            // always say whether core was checked
            + ['core' => $coreStatus['ran'] ? ['ran' => true, 'direction' => $coreStatus['direction'] ?? null, 'source' => $coreStatus['source'] ?? 'local']
                + (isset($coreStatus['commerce_skipped']) ? ['commerce_skipped' => $coreStatus['commerce_skipped'], 'commerce_note' => 'Adobe Commerce: core checks cover open-source packages only; these Commerce packages were not checked'] : []) + self::coreSummary($core, ['core_limit' => $limits['core']] + $a) : ['ran' => false, 'reason' => $coreStatus['reason']] + (isset($coreStatus['warm']) ? ['warm' => $coreStatus['warm']] : [])];
    }

    /**
     * Problems in the extension itself, all of them: they are few.
     *
     * @param array<string, mixed> $report
     * @return array{extension_findings?: list<array<string, mixed>>}
     */
    private static function extensionFindings(array $report): array
    {
        return ($report['extension_findings'] ?? []) === [] ? [] : ['extension_findings' => array_map(static fn (array $f): array => array_filter(['at' => "{$f['file']}:{$f['line']}",
            'severity' => $f['severity'], 'message' => $f['message'], 'fix' => $f['fix'], 'coverage' => $f['coverage'] ?? null, 'rule' => $f['rule']]), $report['extension_findings'])];
    }

    /**
     * Deprecated items the extension uses, over all packages of the run: newly deprecated ones first, then the most used.
     * The rest is in the reports.
     *
     * @param list<array{range: \CodeSurface\Check\Range, dir: string, report: array<string, mixed>}> $results
     * @return array{deprecated_uses?: array<string, mixed>}
     */
    private static function deprecatedUses(array $results): array
    {
        $all = [];
        foreach ($results as $r) {
            foreach ($r['report']['deprecated_uses'] ?? [] as $d) {
                $all[] = array_filter(['package' => $r['range']->package, 'key' => $d['key'], 'note' => $d['note'], 'new' => $d['new'], 'count' => count($d['places']),
                    'at' => array_map(static fn (array $p): string => "{$p['file']}:{$p['line']}", array_slice($d['places'], 0, 3))]);
            }
        }
        usort($all, static fn (array $a, array $b): int => (isset($b['new']) <=> isset($a['new'])) ?: ($b['count'] <=> $a['count']) ?: strcmp($a['key'], $b['key']));
        return $all === [] ? [] : ['deprecated_uses' => ['total' => count($all), 'items' => array_slice($all, 0, 20)]];
    }

    /**
     * Functions the extension builds on whose code changed behind the same signature, over all packages of the run. How they
     * changed is in the reports.
     *
     * @param list<array{range: \CodeSurface\Check\Range, dir: string, report: array<string, mixed>}> $results
     * @return array{code_to_read?: array<string, mixed>}
     */
    private static function codeToRead(array $results): array
    {
        $all = [];
        foreach ($results as $r) {
            foreach ($r['report']['code_to_read'] ?? [] as $c) {
                $all[] = array_filter(['key' => $c['key'], 'calls' => $c['calls'] ?? null, 'at' => array_slice($c['uses'], 0, 3), 'report' => $r['dir'] . '/check.md']);
            }
        }
        return $all === [] ? [] : ['code_to_read' => ['total' => count($all), 'items' => array_slice($all, 0, 20)]];
    }

    /** A finding in an answer, without empty fields. @param array<string, mixed> $x @return array<string, mixed> */
    private static function compactFinding(array $x): array
    {
        $f = [
            'at' => $x['usage']['file'] . ':' . $x['usage']['line'], 'how' => $x['usage']['how'], 'key' => $x['item']['key'], 'change' => $x['change'],
            'severity' => $x['severity'], 'severity_reason' => $x['severity_reason'] ?? null, 'rules' => $x['rules'], 'coverage' => $x['coverage']['verdict'] ?? null,
            'docs' => array_map(static fn (array $d): string => "{$d['file']}#{$d['anchor']}:{$d['line']}", $x['docs']),
        ];
        return array_filter($f, static fn ($v): bool => $v !== null && $v !== [] && $v !== '');
    }

    private function listChecks(array $a): array
    {
        $checks = (new \CodeSurface\Check\CheckList($this->checks, $this->catalog))->list(isset($a['extension']) ? (string) $a['extension'] : null, isset($a['package']) ? (string) $a['package'] : null);
        return ['reports_dir' => $this->checks] + self::page($checks, $a);
    }

    /**
     * Core reports in a check answer: one entry per module or framework part, findings breaking and
     * possibly-breaking by default (core_severity: "all" for every severity), paged per module.
     *
     * @param list<array{range: \CodeSurface\Check\Range, dir: string, report: array<string, mixed>}> $core
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function coreSummary(array $core, array $a): array
    {
        $all = ($a['core_severity'] ?? null) === 'all';
        $offset = max(0, (int) ($a['core_offset'] ?? 0));
        $limit = min(self::MAX_LIMIT, max(0, (int) ($a['core_limit'] ?? 20)));
        $modules = [];
        $quiet = [];
        $installed = null;
        $vendorNotes = [];
        foreach ($core as $r) {
            $rep = $r['report'];
            if (isset($rep['core']['vendor'])) {
                $vendorNotes[] = "{$rep['package']}: {$rep['core']['vendor']}"; // the check used the release's code
            }
            foreach ([$rep['core']['verified_from'], $rep['core']['verified_to']] as $v) {
                if (str_starts_with((string) $v, 'vendor@')) {
                    $installed = substr((string) $v, 7);
                }
            }
            $findings = array_values(array_filter($rep['findings'], static fn (array $f): bool => $all || $f['severity'] !== 'additive'));
            $own = self::extensionFindings($rep);
            if ($findings === [] && $own === []) {
                $quiet[] = $rep['package'];
                continue;
            }
            $modules[] = [
                'package' => $rep['package'], 'package_versions' => "{$rep['core']['package_from']}..{$rep['core']['package_to']}",
                'counts' => $rep['counts']['by_severity'], 'total' => count($findings), 'offset' => $offset,
                'items' => array_map(self::compactFinding(...), array_slice($findings, $offset, $limit)),
                'report_json' => $r['dir'] . '/check.json',
            ] + $own;
        }
        usort($modules, static fn (array $x, array $y): int => ($y['counts']['breaking'] <=> $x['counts']['breaking']) ?: strcmp($x['package'], $y['package']));
        sort($quiet, SORT_STRING);
        $first = $core[0]['report'] ?? null;
        return [
            'range' => $first === null ? null : ['from' => $first['from'], 'to' => $first['to'], 'reason' => $first['core']['range_reason']],
            'verification' => self::verificationText($installed),
            'severities' => $all ? 'all' : 'breaking, possibly-breaking',
            'modules' => $modules,
            'modules_without_findings' => $quiet,
        ] + ($vendorNotes === [] ? [] : ['vendor_notes' => $vendorNotes]) + ($first === null || !isset($first['chain_expansion']) ? [] : [
            // core packages added because a chain or an inherited member needed them
            'added_for_chains' => array_map(static fn (array $x): array => ['package' => $x['package'], 'for' => $x['classes']], $first['added_for_chains'] ?? []),
        ] + ($first['chain_expansion']['cap_hit'] === null ? [] : [
            'chain_cap' => ['hit' => $first['chain_expansion']['cap_hit'], 'unresolved' => $first['chain_expansion']['unresolved']],
        ]));
    }

    /** Plain wording for the vendor/ check of core snapshots (an "unverified" flag read like a warning). */
    public static function verificationText(?string $installed): string
    {
        return $installed === null
            ? 'The installed release is not in this range; all snapshots come from the sources repo (vendor/ is only compared for the installed release).'
            : "Verified against vendor/ only for the installed release ($installed); other releases come from the sources repo.";
    }

    /**
     * Unmatched usages in a check answer: counts per group and a page of the actionable list only. Full lists stay in
     * check.json and check.md.
     *
     * @param array<string, mixed> $u
     * @param array<string, mixed> $a
     * @return array<string, mixed>
     */
    private static function unmatchedSummary(array $u, array $a, string $report): array
    {
        $offset = max(0, (int) ($a['unmatched_offset'] ?? 0));
        $limit = min(self::MAX_LIMIT, max(0, (int) ($a['unmatched_limit'] ?? 20)));
        return [
            'total' => $u['total'],
            'groups' => $u['groups'],
            'reasons' => $u['reasons'] ?? [],
            'untyped_calls' => $u['untyped_calls'],
            'untyped_first' => array_map(static fn (array $x): string => "{$x['file']}:{$x['line']} {$x['receiver']}->{$x['method']}()", array_slice($u['untyped_list'] ?? [], 0, 20)),
            'actionable_total' => count($u['actionable']),
            'actionable' => array_slice($u['actionable'], $offset, $limit),
            'actionable_offset' => $offset,
            'full_list' => $report,
        ];
    }

    /** @return list<string> the asked package (its name becomes a folder of the store), or all */
    private function packagesOf(array $a): array
    {
        if (!isset($a['package'])) {
            return $this->catalog->packages();
        }
        $p = self::req($a, 'package');
        if (!\CodeSurface\Store\StoreLayout::isPackage($p)) {
            throw new \InvalidArgumentException("Not a composer package name: $p");
        }
        return [$p];
    }

    private function search(array $a): array
    {
        $q = self::words(self::req($a, 'query'));
        $limit = min(self::MAX_LIMIT, max(1, (int) ($a['limit'] ?? 50)));
        $hits = [];
        $total = 0;
        foreach ($this->packagesOf($a) as $p) {
            $dir = rtrim($this->store, '/') . '/b' . BuilderVersion::CURRENT . "/$p/diffs";
            foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $range) {
                if (!is_file("$dir/$range/diff.json")) {
                    continue;
                }
                foreach (json_decode((string) file_get_contents("$dir/$range/diff.json"), true)['items'] as $i) {
                    if (self::matches($i['key'], $q) && (!isset($a['kind']) || $i['kind'] === $a['kind']) && (!isset($a['severity']) || $i['severity'] === $a['severity'])) {
                        $total++;
                        if (count($hits) < $limit) {
                            $hits[] = ['package' => $p, 'diff' => $range] + self::item($i);
                        }
                    }
                }
            }
        }
        return ['query' => $a['query'], 'total' => $total, 'items' => $hits];
    }

    /** Lower-case words of a query; null when there is no query. @return list<string>|null */
    public static function words(mixed $query): ?array
    {
        if ($query === null) {
            return null;
        }
        $words = preg_split('~\s+~', strtolower(trim((string) $query)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return $words === [] ? null : $words;
    }

    /** True when the key contains every word (or there are no words). @param list<string>|null $words */
    public static function matches(string $key, ?array $words): bool
    {
        $k = strtolower($key);
        foreach ($words ?? [] as $w) {
            if (!str_contains($k, $w)) {
                return false;
            }
        }
        return true;
    }

    private static function item(array $i): array
    {
        return [
            'kind' => $i['kind'], 'key' => $i['key'], 'change' => $i['change'], 'severity' => $i['severity'], 'impacts' => $i['impacts'], 'rules' => $i['rules'],
            'coverage' => $i['coverage'] === null ? null : ['verdict' => $i['coverage']['verdict'], 'provider' => $i['coverage']['provider'], 'reason' => $i['coverage']['reason']],
            'docs' => array_map(static fn (array $d): string => "{$d['file']}#{$d['anchor']}:{$d['line']}", $i['docs']),
            'before' => $i['before'] === null ? null : $i['before']['source'][0]['path'] . ':' . $i['before']['source'][0]['line'],
            'after' => $i['after'] === null ? null : $i['after']['source'][0]['path'] . ':' . $i['after']['source'][0]['line'],
            'changes' => array_map(static fn (array $c): array => ['path' => $c['path'], 'rule' => $c['rule']], $i['changes']),
        ];
    }

    /** @param list<mixed> $items */
    private static function page(array $items, array $a): array
    {
        $offset = max(0, (int) ($a['offset'] ?? 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) ($a['limit'] ?? 50)));
        return ['total' => count($items), 'offset' => $offset, 'limit' => $limit, 'items' => array_slice($items, $offset, $limit)];
    }

    private static function req(array $a, string $k): string
    {
        if (!isset($a[$k]) || !is_string($a[$k]) || $a[$k] === '') {
            throw new \InvalidArgumentException("Missing argument: $k");
        }
        return $a[$k];
    }

    /** @return array{0: string, 1: ?string} */
    private function version(string $package, string $v): array
    {
        return \CodeSurface\Version\ShortVersion::isShort($v) ? \CodeSurface\Version\ShortVersion::resolve($v, $this->resolver()->for($package)->tags()) : [$v, null];
    }

    private function resolver(): SourceResolver
    {
        return new SourceResolver(AppContext::locatorOrNull($this->rc, $this->appRoot), PackageConfig::load(), $this->appRoot, $this->coreSource, AppContext::sourcesRepos($this->rc), $this->rc->tempRoot, surfaces: \CodeSurface\App\DiffServiceFactory::surfaces($this->rc));
    }
}
