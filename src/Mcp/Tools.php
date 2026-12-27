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
use CodeSurface\Snapshot\ItemText;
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
        $text = static fn (string $d): array => ['type' => 'string', 'description' => $d];
        $int = static fn (int $min, string $d = ''): array => ['type' => 'integer', 'minimum' => $min] + ($d === '' ? [] : ['description' => $d]);
        $page = ['offset' => $int(0), 'limit' => $int(1) + ['maximum' => self::MAX_LIMIT]];
        $pkg = ['type' => 'string'];
        $kind = ['type' => 'string', 'enum' => \CodeSurface\Snapshot\Kind::ids()];
        $sev = ['type' => 'string', 'enum' => ['breaking', 'possibly-breaking', 'additive']];
        $ver = ['type' => 'string'];
        $change = ['type' => 'string', 'enum' => ['added', 'removed', 'changed']];
        $query = $text('Words the key must all contain');
        $tool = static fn (string $name, string $description, array $properties, array $required = []): array => ['name' => $name, 'description' => $description,
            'inputSchema' => ['type' => 'object'] + ($required === [] ? [] : ['required' => $required]) + ['properties' => $properties]];
        return [
            $tool('list_versions', 'Indexed packages with their versions and diffs; without package, Magento core is summed up.',
                ['package' => $pkg, 'with_tags' => ['type' => 'boolean', 'description' => 'Also versions the source has']]),
            $tool('get_surface', 'What a version of a package declares, with file and line: classes, signatures, events, di.xml, layout, templates, database schema, settings, routes, REST, GraphQL, cron jobs, permissions, queues. Without package it searches all packages of a Magento or Mage-OS release (needs query).',
                ['package' => $text('Composer name: magento/module-quote, magento/framework.app, hyva-themes/magento2-theme-module'), 'version' => $text('1.5.7 (1.5: its newest tag), 2.4.8-p5, mageos-4.2.0. Several with commas, or all (needs package), show in which versions each item is: use it to find since when something exists'), 'kind' => $kind, 'query' => $query] + $page, ['version']),
            $tool('diff', 'What changed between two versions of a Hyvä, Magewire or Magento package, with severity.',
                ['package' => $pkg, 'from' => $ver, 'to' => $ver, 'kind' => $kind, 'severity' => $sev, 'change' => $change, 'query' => $query,
                    'notes' => ['type' => 'boolean', 'description' => 'Also upgrade notes without a matching change'],
                    'shared_notes' => ['type' => 'boolean', 'description' => 'Also notes shared with other packages']] + $page, ['package', 'from', 'to']),
            $tool('check_extension', 'Which changes of the Hyvä, Magewire and Magento core packages it uses affect an extension or theme folder: findings with file:line, severity and coverage by compat modules.',
                ['path' => $text('Folder, absolute or relative to the Magento root'), 'package' => $text('Check this package only from/to; default: what composer.json allows'), 'from' => $ver, 'to' => $ver, 'severity' => $sev,
                    'ranges' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Several packages, each <package>:<from>..<to>; not together with package'],
                    'core' => ['type' => 'boolean', 'description' => 'false skips Magento core'],
                    'core_from' => $text('Default: installed release'),
                    'core_to' => $text('Default: newest of the same line'),
                    'core_severity' => ['type' => 'string', 'enum' => ['default', 'all'], 'description' => 'all adds additive findings'],
                    'core_offset' => $int(0), 'core_limit' => $int(0, 'Per module') + ['maximum' => self::MAX_LIMIT],
                    'unmatched_offset' => $int(0), 'unmatched_limit' => $int(0) + ['maximum' => self::MAX_LIMIT]] + $page, ['path']),
            $tool('list_checks', 'Reports of earlier checks: extension, range, counts, and whether they are stale.', ['extension' => $text('Folder relative to the Magento root'), 'package' => $pkg] + $page),
            $tool('compare_releases', 'What differs between two Magento or Mage-OS releases: size per core package, every change that fits query, kind or change, or where an extension touches core.',
                ['from' => $text('2.4.9, 2.4.8-p5, mageos-4.2.0'), 'to' => $ver, 'package' => $text('Only this core package'), 'extension' => $text('Folder relative to the Magento root'),
                    'map' => ['type' => 'boolean', 'description' => 'Also the Mage-OS to Magento package map'], 'severity' => $sev, 'change' => $change, 'kind' => $kind, 'query' => $query] + $page, ['from', 'to']),
            $tool('search_changes', 'Search all diffs that were already built. Nothing found does not prove that nothing changed.',
                ['query' => $query, 'package' => $pkg, 'kind' => $kind, 'severity' => $sev, 'limit' => $page['limit']], ['query']),
            $tool('search_codebases', 'Which of your indexed codebases use or declare something (class, method, plugin, event, template, table, setting, endpoint, cron job, permission, Composer package), without their code. Without query it lists the codebases.', [
                'query' => $text('Words a line must all contain: "plugin CartManagementInterface", "column: quote", "cron", "webapi", "queue consumer"'),
                'in' => $text('uses, offers (what it declares), check (what an upgrade breaks); default uses,offers'),
                'codebase' => $text('Part of a codebase name'),
                'limit' => $int(0, 'Lines shown per codebase, default 5; all are counted') + ['maximum' => self::MAX_LIMIT]]),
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

    /** Said when nothing is found: what an empty answer does not mean, and what has to be read in the code */
    private const LIMITS = 'The index has names, signatures and places, not what a method does inside: for that, read the file in that version. Not in it: CSS, tests.';

    /** Releases searched in one call without package; each is a few hundred files. */
    private const MAX_RELEASES = 5;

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
            $answer = ['searched' => $r['searched'], 'with_match' => count($r['codebases']), 'lines' => $r['total'], 'codebases' => $r['codebases']] + (isset($r['words']) ? ['lines_per_word' => $r['words'], 'hint' => 'No line has all words. Search again without a word that has 0 lines.'] : []) + ($r['total'] === 0 ? ['limits' => \CodeSurface\Codebase\CodebaseRepo::LIMITS] : []);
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
                && (!isset($a['severity']) || $i['severity'] === $a['severity']) && (!isset($a['change']) || $i['change'] === $a['change']) && self::matches($i['key'], $q)));
            return $head + ['package' => $package, 'counts' => $d['counts']] + self::page(array_map(self::item(...), $items), $a);
        }
        if (array_intersect_key($a, ['query' => 1, 'kind' => 1, 'change' => 1]) !== []) {
            return $this->changesOf($c, $a);
        }
        $rows = array_values(array_filter($c['packages'], static fn (array $r): bool => $r['items'] > 0));
        return $head + ['only_from' => $c['only_from'], 'only_to' => $c['only_to'], 'additions' => $c['additions']]
            + self::page(array_map(static fn (array $r): array => ['package' => $r['package'], 'items' => $r['items'], 'by_severity' => $r['by_severity']], $rows), $a);
    }

    /** The changed items of all packages of two releases that fit the filters; those of a package only one release has are added or removed with it. */
    private function changesOf(array $c, array $a): array
    {
        $words = self::words($a['query'] ?? null);
        $fits = static fn (array $i, string $change): bool => (!isset($a['kind']) || $i['kind'] === $a['kind']) && (!isset($a['change']) || $change === $a['change']) && self::matches($i['key'], $words);
        $lines = [];
        foreach ($c['packages'] as $r) {
            if ($r['items'] === 0) {
                continue;
            }
            foreach (json_decode((string) file_get_contents($r['diff']), true)['items'] as $i) {
                if ($fits($i, $i['change']) && (!isset($a['severity']) || $i['severity'] === $a['severity'])) {
                    $lines[] = "{$r['package']}: " . self::item($i);
                }
            }
        }
        $without = count($c['missing']) + count($c['unavailable']);
        foreach (isset($a['severity']) ? [] : [['added', $c['only_to'], $c['to']['release']], ['removed', $c['only_from'], $c['from']['release']]] as [$change, $packages, $release]) {
            foreach (isset($a['change']) && $a['change'] !== $change ? [] : $packages as $p) {
                if (!$this->catalog->has($p, $release)) {
                    $without++;
                    continue;
                }
                foreach (json_decode((string) file_get_contents($this->catalog->snapshotPath($p, $release)), true)['items'] as $i) {
                    if ($fits($i, $change)) {
                        $text = ItemText::of($i['kind'], $i['key'], $i['attributes'], true);
                        $lines[] = "$p: $change with the whole package {$i['kind']} {$i['key']}" . ($text === '' ? '' : " $text") . " | {$i['source'][0]['path']}:{$i['source'][0]['line']}";
                    }
                }
            }
        }
        sort($lines, SORT_STRING);
        return ['from' => $c['from'], 'to' => $c['to'], 'relation' => $c['relation']] + self::page($lines, $a) + ($without === 0 ? [] : ['packages_without_data' => $without]);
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

    /** Items of a package or of all packages of a release, in one version or several, one line each. */
    private function surface(array $a): array
    {
        $words = self::words($a['query'] ?? null);
        $asked = array_values(array_unique(preg_split('~[\s,]+~', self::req($a, 'version'), -1, PREG_SPLIT_NO_EMPTY) ?: []));
        $kind = isset($a['kind']) ? self::req($a, 'kind') : null;
        $notes = [];
        $without = [];
        $found = ['key' => [], 'details' => []];
        $other = [];
        if (isset($a['package'])) {
            $p = self::req($a, 'package');
            $versions = $asked === ['all'] ? $this->catalog->versions($p) : [];
            foreach ($asked === ['all'] ? [] : $asked as $v) {
                [$versions[], $note] = $this->version($p, $v);
                array_push($notes, ...($note === null ? [] : [$note]));
            }
            $packages = array_fill_keys($versions, [$p]);
        } else {
            if ($words === null) {
                throw new \InvalidArgumentException('Without package a query is needed: words the item key must contain');
            }
            $core = \CodeSurface\Core\CoreSources::forRuntime($this->rc, false, false);
            $resolver = new \CodeSurface\Core\CoreRangeResolver($core, null);
            if (count($asked) > self::MAX_RELEASES || $asked === ['all']) {
                throw new \InvalidArgumentException('Without package at most ' . self::MAX_RELEASES . ' releases can be searched at once. Find the package in one release first, then ask with package and version "all".');
            }
            $packages = [];
            foreach ($asked as $v) {
                $release = $resolver->releaseOf($v, 'version');
                $packages[$release] = $core->storePackages($release);
            }
        }
        $counts = [];
        foreach ($packages as $v => $names) {
            $v = (string) $v;
            foreach ($names as $p) {
                if (!$this->catalog->has($p, $v)) {
                    if (!isset($a['package'])) {
                        $without[$p] = true;
                        continue;
                    }
                    $this->build($p, $v);
                }
                $json = (string) file_get_contents($this->catalog->snapshotPath($p, $v));
                if (!isset($a['package']) && !self::matches($json, array_map(static fn (string $w): string => substr((string) json_encode($w, JSON_UNESCAPED_SLASHES), 1, -1), $words ?? []))) {
                    continue;
                }
                $s = json_decode($json, true);
                $counts = isset($a['package']) ? array_filter($s['counts']) : [];
                if (isset($a['package']) && count($words ?? []) === 1 && ($kind ?? 'php-api') === 'php-api') {
                    foreach (self::inherited($s['items'], $words[0]) as [$i, $by]) {
                        $found['key'][rtrim("php-api {$i['key']} " . ItemText::of('php-api', $i['key'], $i['attributes'], true)) . " (inherited by $by)"][$v] = "{$i['source'][0]['path']}:{$i['source'][0]['line']}";
                    }
                }
                foreach ($s['items'] as $i) {
                    $inKey = self::matches($i['key'], $words);
                    if ($kind !== null && $i['kind'] !== $kind) {
                        if ($inKey) {
                            $other[$i['kind']]["$p {$i['key']}"] = true;
                        }
                        continue;
                    }
                    if (!$inKey && $found['key'] !== []) {
                        continue;
                    }
                    $text = ItemText::of($i['kind'], $i['key'], $i['attributes'], true);
                    if ($inKey || self::matches("{$i['kind']} {$i['key']} $text", $words)) {
                        $line = (isset($a['package']) ? '' : "$p: ") . "{$i['kind']} {$i['key']}" . ($text === '' ? '' : " $text");
                        $found[$inKey ? 'key' : 'details'][$line][$v] = "{$i['source'][0]['path']}:{$i['source'][0]['line']}";
                    }
                }
            }
        }
        // names first; what an item says about itself (the class of an endpoint, the type of a preference) only when no name matches
        $by = $found['key'] !== [] ? 'key' : 'details';
        $versions = array_map(strval(...), array_keys($packages));
        // only with "all" are neighbours in the list neighbours for real
        $list = static fn (array $some): string => $asked === ['all'] ? self::spans($some, $versions) : implode(', ', $some);
        $lines = [];
        $seen = [];
        foreach ($found[$by] as $line => $places) {
            $seen += $places;
            $lines[] = "$line | " . $places[array_key_last($places)] . (count($versions) > 1 ? ' | in ' . $list(array_map(strval(...), array_keys($places))) : '');
        }
        $missing = array_values(array_filter($versions, static fn (string $v): bool => !isset($seen[$v])));
        $answer = (isset($a['package']) ? ['package' => $a['package']] : []) + (count($versions) === 1 ? ['version' => $versions[0]] : ['versions' => $versions === [] ? 'none' : $list($versions)])
            + ($notes === [] ? [] : ['resolved' => $notes]) + ($words === null && $counts !== [] ? ['counts' => $counts] : []) + self::page($lines, $a)
            + ($lines !== [] && $missing !== [] ? ['nothing_in' => $list($missing)] : [])
            + ($lines !== [] && $by === 'details' && $words !== null ? ['matched' => 'No name has all words; these lines have them in their details.'] : []);
        if (($lines === [] || $missing !== []) && str_contains(implode(' ', $words ?? []), '::')) {
            $answer += ['inherited' => 'A method is listed at the class or trait that declares it. Parents and traits in the same package were searched too; for others, search the method name alone.'];
        }
        if ($lines === []) {
            $answer += ($other === [] ? [] : ['found_in_other_kinds' => array_map(count(...), $other)])
                + ['hint' => $other !== [] ? 'Ask again without kind, or with one of these.' : (count($words ?? []) > 1 ? 'No item has all these words. Try again with only the most specific one.' : 'Not declared under this name' . (isset($a['package']) ? ' in this package. Without package, all packages of a Magento release are searched.' : '.'))]
                + ['limits' => self::LIMITS];
        }
        return $answer + ($without === [] ? [] : ['packages_without_data' => $lines === [] ? array_map(strval(...), array_keys($without)) : count($without)]);
    }

    /**
     * For `Class::method` of a class that does not declare the method itself: the nearest declaration in its traits, parents and interfaces, within the package.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{0: array<string, mixed>, 1: string}> the method, and the class that was asked for
     */
    private static function inherited(array $items, string $word): array
    {
        if (preg_match('~^(?:method:)?\\\\?([^:]+)::(\w+)(?:\(\))?$~', $word, $m) !== 1) {
            return [];
        }
        $classes = $methods = [];
        foreach ($items as $i) {
            if ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'class:')) {
                $classes[strtolower(substr($i['key'], 6))] = $i;
            } elseif ($i['kind'] === 'php-api' && str_starts_with($i['key'], 'method:') && str_ends_with(strtolower($i['key']), "::$m[2]")) {
                $methods[strtolower(substr($i['key'], 7, -strlen("::$m[2]")))] = $i;
            }
        }
        $out = [];
        foreach ($classes as $name => $class) {
            if (($name !== $m[1] && !str_ends_with($name, "\\$m[1]")) || isset($methods[$name])) {
                continue;
            }
            $next = [$name];
            $seen = [];
            while ($next !== []) {
                $c = (string) array_shift($next);
                if (isset($methods[$c])) {
                    $out[] = [$methods[$c], substr($class['key'], 6)];
                    break;
                }
                if (!isset($seen[$c]) && isset($classes[$c])) {
                    $of = $classes[$c]['attributes'];
                    array_push($next, ...array_map(strtolower(...), [...($of['traits'] ?? []), ...($of['extends'] ?? []), ...($of['implements'] ?? [])]));
                }
                $seen[$c] = true;
            }
        }
        return $out;
    }

    private function build(string $package, string $version): void
    {
        try {
            (new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource($this->appRoot), new StoreLayout($this->store), PackageConfig::load(), BuilderVersion::CURRENT, $this->rc->dataDir,
                DiffServiceFactory::lock($this->store, BuilderVersion::CURRENT, $this->rc)))->build($package, $version, $this->resolver()->for($package));
        } catch (\CodeSurface\Snapshot\SnapshotExists) {
            // built by another process meanwhile
        }
    }

    /**
     * Versions as text, neighbours in $all as a range: `1.3.11..1.5.7, 1.6.1`.
     *
     * @param list<string> $some
     * @param list<string> $all
     */
    private static function spans(array $some, array $all): string
    {
        $out = [];
        $has = array_fill_keys($some, true);
        $from = $to = null;
        foreach ([...$all, null] as $v) {
            if ($v !== null && isset($has[$v])) {
                $from ??= $v;
                $to = $v;
            } elseif ($from !== null) {
                $out[] = $from === $to ? $from : "$from..$to";
                $from = null;
            }
        }
        return implode(', ', $out);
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
            'package' => $p, 'from' => $f, 'to' => $t] + ($resolved !== [] ? ['resolved' => $resolved] : []) + ['counts' => $d['counts'], 'coverage' => $d['coverage']['verdicts'] ?? null,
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
                            $hits[] = "$p $range: " . self::item($i);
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

    /** A changed item in one line: change, rating, kind, key, then what changed with both values or what a new or removed one is, and its place. */
    private static function item(array $i): string
    {
        $side = $i['after'] ?? $i['before'];
        $changes = array_map(static fn (array $c): string => ItemText::cut("{$c['path']}: " . ItemText::value($c['before'] ?? null) . ' → ' . ItemText::value($c['after'] ?? null)), $i['changes']);
        $text = $changes === [] && isset($side['attributes']) ? ItemText::of($i['kind'], $i['key'], $side['attributes'], true) : implode('; ', $changes);
        // the rating is the worst of all uses; say so when it depends on the use
        $by = count(array_unique($i['impacts'])) > 1 ? ' (' . implode(', ', array_map(static fn (string $use, string $s): string => "$use: $s", array_keys($i['impacts']), $i['impacts'])) . ')' : '';
        return "{$i['change']} {$i['severity']}$by {$i['kind']} {$i['key']}" . ($text === '' ? '' : " $text") . " | {$side['source'][0]['path']}:{$side['source'][0]['line']}"
            . ($i['coverage'] === null || $i['coverage']['reason'] === 'coverage.no-evidence' ? '' : " | compat layer: {$i['coverage']['verdict']} " . ItemText::value($i['coverage']['provider']))
            . ($i['docs'] === [] ? '' : ' | upgrade notes: ' . implode(', ', array_map(static fn (array $d): string => "{$d['file']}#{$d['anchor']}:{$d['line']}", $i['docs'])));
    }

    /** @param list<mixed> $items */
    private static function page(array $items, array $a): array
    {
        $offset = max(0, (int) ($a['offset'] ?? 0));
        $limit = min(self::MAX_LIMIT, max(1, (int) ($a['limit'] ?? 50)));
        return ['total' => count($items)] + ($offset + $limit < count($items) ? ['next_offset' => $offset + $limit] : []) + ['items' => array_slice($items, $offset, $limit)];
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
