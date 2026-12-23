<?php

declare(strict_types=1);

namespace CodeSurface\Runtime;

use CodeSurface\Support\Paths;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Every per-instance path of the tool. The same code runs from a dev clone (a git checkout of this
 * repository: data stays in `<tool>/var`) and from a read-only toolset copy (data in
 * `<app-root>/var/code-surface`). Precedence per setting: CLI option, env var, config file, default.
 * `config/*.php` (packages, docs sources, pairs, compat, builder versions) belongs to the tool version and is
 * not resolved here.
 */
final class RuntimeConfig
{
    public const DATA_FOLDER = 'var/code-surface';
    /** Default repos, relative to the shared folder (see sharedDefault()). */
    public const CORE_REPO = 'magento-sources/magento-sources.git';
    /** Sources of packages with sharing class `private`. */
    public const CORE_REPO_PRIVATE = 'magento-sources/magento-sources-private.git';
    /** The surfaces repos: compact snapshots and core diffs, one branch per release. */
    public const SURFACES_REPO = 'magento-surfaces/magento-surfaces.git';
    public const SURFACES_REPO_PRIVATE = 'magento-surfaces/hyva-surfaces-private.git';
    /** Placeholder for `shared_repos`, where the original shared repos live: `<root>/<magento-sources|magento-surfaces>/<repo>.git`. Only printed in fetch commands. */
    public const SHARED_REPOS = '/path/to/shared-repos';
    public const CHAIN_ROUNDS = 3;
    public const CHAIN_PACKAGES = 10;
    public const STORE_LOCK_TIMEOUT = 120;
    /** Parallel core builds: child processes at once; 1 builds in the check's own process. */
    public const BUILD_JOBS = 4;
    /** The shared read-only core store, used when this folder exists. */
    public const CORE_STORE = 'code-surface-core/current';
    /** Parallel builds of `core-store build` (8 by default). */
    public const CORE_STORE_JOBS = 8;

    /**
     * @param list<string> $clones folders whose git checkouts are package clones
     * @param array<string, string> $clonePaths package => clone path
     * @param array<string, string> $origins setting => option|env|config|default
     */
    private function __construct(
        public readonly string $toolRoot,
        public readonly bool $devClone,
        public readonly ?string $appRoot,
        public readonly ?string $dataDir,
        private readonly ?string $store,
        private readonly ?string $checks,
        public readonly ?string $docs,
        public readonly array $clones,
        public readonly array $clonePaths,
        /** Git address of the upgrade notes; no default: they are internal to Hyvä */
        public readonly ?string $notesUrl,
        public readonly string $tempRoot,
        public readonly ?string $configFile,
        public readonly array $origins,
        /** Group that owns the data folder (default: the application root's group, e.g. www-data). */
        public readonly ?int $group = null,
        /** @var list<string> users that must be able to write the data folder (default: app root owner, and ai where that user exists) */
        public readonly array $writers = [],
        /** Composer repository for Magento core packages (Mage-OS mirror by default). */
        public readonly string $coreMirror = \CodeSurface\Core\MirrorClient::DEFAULT_URL,
        /** The magento-sources repo: the default core source (bare, read-only). */
        public readonly string $coreRepo = self::CORE_REPO,
        /** Download releases the repo lacks from the core mirror (opt-in). */
        public readonly bool $coreMirrorFallback = false,
        /** Rounds of core packages added for chains and inherited members. */
        public readonly int $chainRounds = self::CHAIN_ROUNDS,
        /** Most core packages added for chains and inherited members in one check run. */
        public readonly int $chainPackages = self::CHAIN_PACKAGES,
        /** Seconds a build waits for another process building the same snapshot or diff. */
        public readonly int $storeLockTimeout = self::STORE_LOCK_TIMEOUT,
        public readonly int $buildJobs = self::BUILD_JOBS,
        /** Shared core store root (with `b<N>/` inside), or null when there is none. */
        public readonly ?string $coreStore = null,
        public readonly int $coreStoreJobs = self::CORE_STORE_JOBS,
        /** The private sources repo. */
        public readonly string $coreRepoPrivate = self::CORE_REPO_PRIVATE,
        public readonly string $surfacesRepo = self::SURFACES_REPO,
        /** The private surfaces repo. */
        public readonly string $surfacesRepoPrivate = self::SURFACES_REPO_PRIVATE,
        public readonly string $sharedRepos = self::SHARED_REPOS,
        /** @var list<string> folders of rule packs that are not part of the tool (Pack\Pack) */
        public readonly array $packs = [],
        /** @var list<int> user ids whose config file and rule packs may run, besides the current user and root (Support\TrustedCode) */
        public readonly array $trustedOwners = [],
    ) {
    }

    /**
     * @param array{app-root?: ?string, store?: ?string, checks?: ?string} $options
     * @param array<string, string> $env
     */
    public static function resolve(array $options = [], ?array $env = null, ?string $cwd = null, ?string $toolRoot = null): self
    {
        $env ??= getenv();
        $toolRoot = rtrim($toolRoot ?? Paths::toolRoot(), '/');
        $cwd ??= (string) getcwd();
        $origins = [];
        $pick = static function (string $name, ?string $option, ?string $envVar, array $config, ?string $key, \Closure $default) use ($env, &$origins): mixed {
            if ($option !== null && $option !== '') {
                $origins[$name] = 'option';
                return $option;
            }
            if ($envVar !== null && isset($env[$envVar]) && $env[$envVar] !== '') {
                $origins[$name] = "env $envVar";
                return $env[$envVar];
            }
            if ($key !== null && isset($config[$key]) && $config[$key] !== '' && $config[$key] !== []) {
                $origins[$name] = 'config';
                return $config[$key];
            }
            $origins[$name] = 'default';
            return $default();
        };

        // The config file can name the application root, so it is looked up from env first.
        $configFile = isset($env['CODE_SURFACE_CONFIG']) && $env['CODE_SURFACE_CONFIG'] !== '' ? $env['CODE_SURFACE_CONFIG'] : null;
        if ($configFile !== null && !is_file($configFile)) {
            throw new \InvalidArgumentException("CODE_SURFACE_CONFIG does not exist: $configFile");
        }
        $trusted = is_dir($toolRoot) ? [(int) fileowner($toolRoot)] : [];
        $named = ($options['app-root'] ?? '') ?: ($env['CODE_SURFACE_APP_ROOT'] ?? '') ?: Paths::findAppRoot($toolRoot);
        if ($named !== null && $named !== '' && is_dir($named)) {
            $trusted[] = (int) fileowner($named);
        }
        $config = $configFile !== null ? self::readConfig($configFile, $trusted) : [];

        $fromCwd = false;
        $appRoot = $pick('app_root', $options['app-root'] ?? null, 'CODE_SURFACE_APP_ROOT', $config, 'app_root',
            static function () use ($cwd, $toolRoot, &$fromCwd): ?string {
                $own = Paths::findAppRoot($toolRoot);
                $found = $own ?? Paths::findAppRoot($cwd);
                $fromCwd = $own === null && $found !== null;
                return $found;
            });
        if ($appRoot !== null) {
            $real = realpath($appRoot);
            if ($real === false) {
                throw new \InvalidArgumentException("Application root does not exist: $appRoot");
            }
            $appRoot = $real;
            if ($configFile === null && is_file($appRoot . '/' . self::DATA_FOLDER . '/config.php')) {
                $configFile = $appRoot . '/' . self::DATA_FOLDER . '/config.php';
                if ($fromCwd) {
                    // the current folder may be somebody else's code: its PHP runs only when the user names the application
                    throw new \InvalidArgumentException("$configFile is not read, because the application was only found through the current folder. If you trust it, set CODE_SURFACE_APP_ROOT=$appRoot (or pass --app-root).");
                }
                $config = self::readConfig($configFile, [...$trusted, (int) fileowner($appRoot)]);
            }
            if (!$fromCwd) {
                $trusted[] = (int) fileowner($appRoot);
            }
        }

        $devClone = file_exists($toolRoot . '/.git');
        $dataDir = $pick('data_dir', null, 'CODE_SURFACE_DATA', $config, 'data_dir',
            static fn (): ?string => $devClone ? $toolRoot . '/var' : ($appRoot !== null ? $appRoot . '/' . self::DATA_FOLDER : null));
        $store = $pick('store', $options['store'] ?? null, 'CODE_SURFACE_STORE', $config, 'store',
            static fn (): ?string => $dataDir === null ? null : $dataDir . '/store');
        $checks = $pick('checks', $options['checks'] ?? null, 'CODE_SURFACE_CHECKS', $config, 'checks',
            static fn (): ?string => $dataDir === null ? null : $dataDir . '/checks');
        $docs = $pick('docs', null, 'CODE_SURFACE_DOCS', $config, 'docs',
            static fn (): ?string => $devClone ? $toolRoot . '/.knowledge/hyva-docs' : ($dataDir === null ? null : $dataDir . '/hyva-docs'));
        $clones = $pick('clones', null, 'CODE_SURFACE_CLONES', $config, 'clones',
            static fn (): array => $appRoot !== null ? [$appRoot . '/local-packages'] : []);
        if (is_string($clones)) {
            $clones = array_values(array_filter(explode(':', $clones), static fn (string $c): bool => $c !== ''));
        }
        $clonePaths = (array) ($config['clone_paths'] ?? []);
        $origins['clone_paths'] = $clonePaths === [] ? 'default' : 'config';
        $notesUrl = $pick('notes_url', null, 'CODE_SURFACE_NOTES_URL', $config, 'notes_url', static fn (): ?string => null);
        $temp = $pick('temp', null, 'TMPDIR', $config, 'temp', static fn (): string => sys_get_temp_dir());
        $accounts = new Accounts();
        $group = $pick('group', null, 'CODE_SURFACE_GROUP', $config, 'group', static fn (): ?int => $appRoot !== null ? (int) filegroup($appRoot) : null);
        if (is_string($group)) {
            $group = $accounts->gid($group) ?? throw new \InvalidArgumentException("Unknown group: $group");
        }
        $writers = $pick('writers', null, 'CODE_SURFACE_WRITERS', $config, 'writers', static function () use ($appRoot, $accounts): array {
            $owner = $appRoot !== null ? $accounts->userName((int) fileowner($appRoot)) : null;
            return array_values(array_unique(array_filter([$owner, $accounts->exists('ai') ? 'ai' : null])));
        });
        $coreRepo = $pick('core_repo', null, 'CODE_SURFACE_CORE_REPO', $config, 'core_repo', static fn (): string => self::sharedDefault(self::CORE_REPO, $toolRoot, $dataDir));
        $coreRepoPrivate = $pick('core_repo_private', null, 'CODE_SURFACE_CORE_REPO_PRIVATE', $config, 'core_repo_private', static fn (): string => self::sharedDefault(self::CORE_REPO_PRIVATE, $toolRoot, $dataDir));
        $surfacesRepo = $pick('surfaces_repo', null, 'CODE_SURFACE_SURFACES_REPO', $config, 'surfaces_repo', static fn (): string => self::sharedDefault(self::SURFACES_REPO, $toolRoot, $dataDir));
        $surfacesRepoPrivate = $pick('surfaces_repo_private', null, 'CODE_SURFACE_SURFACES_REPO_PRIVATE', $config, 'surfaces_repo_private', static fn (): string => self::sharedDefault(self::SURFACES_REPO_PRIVATE, $toolRoot, $dataDir));
        $sharedRepos = $pick('shared_repos', null, 'CODE_SURFACE_SHARED_REPOS', $config, 'shared_repos', static fn (): string => self::SHARED_REPOS);
        $packs = $pick('packs', null, 'CODE_SURFACE_PACKS', $config, 'packs', static fn (): array => []);
        // relative folders: from the config file that names them
        $packsBase = $origins['packs'] === 'config' && $configFile !== null ? dirname((string) realpath($configFile)) : $cwd;
        if (is_string($packs)) {
            // `none` turns off the packs of the config file
            $packs = $packs === 'none' ? [] : array_values(array_filter(explode(':', $packs), static fn (string $p): bool => $p !== ''));
        }
        $fallback = $pick('core_mirror_fallback', null, 'CODE_SURFACE_CORE_MIRROR_FALLBACK', $config, 'core_mirror_fallback', static fn (): bool => false);
        $fallback = is_string($fallback) ? in_array(strtolower($fallback), ['1', 'true', 'yes', 'on'], true) : (bool) $fallback;
        $coreMirror = $pick('core_mirror', null, 'CODE_SURFACE_CORE_MIRROR', $config, 'core_mirror', static fn (): string => \CodeSurface\Core\MirrorClient::DEFAULT_URL);
        $chainRounds = $pick('chain_rounds', null, 'CODE_SURFACE_CHAIN_ROUNDS', $config, 'chain_rounds', static fn (): int => self::CHAIN_ROUNDS);
        $chainPackages = $pick('chain_packages', null, 'CODE_SURFACE_CHAIN_PACKAGES', $config, 'chain_packages', static fn (): int => self::CHAIN_PACKAGES);
        $lockTimeout = $pick('store_lock_timeout', null, 'CODE_SURFACE_STORE_LOCK_TIMEOUT', $config, 'store_lock_timeout', static fn (): int => self::STORE_LOCK_TIMEOUT);
        $coreStore = $pick('core_store', null, 'CODE_SURFACE_CORE_STORE', $config, 'core_store', static function () use ($toolRoot, $dataDir): ?string {
            $dir = self::sharedDefault(self::CORE_STORE, $toolRoot, $dataDir);
            return is_dir($dir) ? $dir : null;
        });
        $coreStoreJobs = $pick('core_store_jobs', null, 'CODE_SURFACE_CORE_STORE_JOBS', $config, 'core_store_jobs', static fn (): int => self::CORE_STORE_JOBS);
        $buildJobs = $pick('build_jobs', null, 'CODE_SURFACE_BUILD_JOBS', $config, 'build_jobs', static fn (): int => self::BUILD_JOBS);
        foreach (['chain_rounds' => $chainRounds, 'chain_packages' => $chainPackages, 'store_lock_timeout' => $lockTimeout, 'build_jobs' => $buildJobs, 'core_store_jobs' => $coreStoreJobs] as $k => $v) {
            if (filter_var($v, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]) === false) {
                throw new \InvalidArgumentException("$k must be a whole number >= 0: " . var_export($v, true));
            }
        }
        if (is_string($writers)) {
            $writers = array_values(array_filter(array_map('trim', explode(',', $writers))));
        }

        return new self(
            $toolRoot,
            $devClone,
            $appRoot,
            self::abs($dataDir, $cwd),
            self::abs($store, $cwd),
            self::abs($checks, $cwd),
            self::abs($docs, $cwd),
            array_values(array_map(static fn (string $c): string => (string) self::abs($c, $cwd), (array) $clones)),
            array_map('strval', $clonePaths),
            $notesUrl === null || $notesUrl === '' ? null : (string) $notesUrl,
            rtrim((string) $temp, '/'),
            $configFile,
            $origins,
            $group,
            array_values(array_map('strval', (array) $writers)),
            rtrim((string) $coreMirror, '/'),
            rtrim((string) $coreRepo, '/'),
            $fallback,
            (int) $chainRounds,
            (int) $chainPackages,
            (int) $lockTimeout,
            max(1, (int) $buildJobs),
            $coreStore === null ? null : rtrim((string) self::abs((string) $coreStore, $cwd), '/'),
            max(1, (int) $coreStoreJobs),
            rtrim((string) $coreRepoPrivate, '/'),
            rtrim((string) $surfacesRepo, '/'),
            rtrim((string) $surfacesRepoPrivate, '/'),
            rtrim((string) $sharedRepos, '/'),
            array_values(array_map(static fn (string $p): string => (string) self::abs($p, $packsBase), (array) $packs)),
            array_values(array_unique($trusted)),
        );
    }

    /**
     * Default place of a shared repo or store: next to an installed toolset (`<toolsets>/code-surface/<version>/` and
     * `<toolsets>/magento-sources/…`) when it is there, else `<data folder>/shared/…`.
     */
    private static function sharedDefault(string $relative, string $toolRoot, ?string $dataDir): string
    {
        $beside = dirname($toolRoot, 2) . '/' . $relative;
        return is_dir($beside) || $dataDir === null ? $beside : rtrim($dataDir, '/') . '/shared/' . $relative;
    }

    /** Resolves from a command's input (options --app-root and --store). Callers pass the result on; only the rule packs are process-wide (Pack\Packs). */
    public static function fromInput(InputInterface $input): self
    {
        $opt = static fn (string $name): ?string => $input->hasOption($name) && is_string($input->getOption($name)) ? $input->getOption($name) : null;
        $rc = self::resolve(['app-root' => $opt('app-root'), 'store' => $opt('store')]);
        \CodeSurface\Pack\Packs::load($rc->packs, $rc->trustedOwners);
        return $rc;
    }

    /** The store root; the data folder is created (group-writable) when it does not exist yet. */
    public function store(): string
    {
        return $this->writable($this->store, 'store');
    }

    public function checks(): string
    {
        return $this->writable($this->checks, 'checks');
    }

    /** Store root without creating anything (null when unresolved). */
    public function storePath(): ?string
    {
        return $this->store;
    }

    public function checksPath(): ?string
    {
        return $this->checks;
    }

    /** @return array<string, mixed> resolved settings for `doctor` and MCP list_versions */
    public function describe(): array
    {
        return [
            'tool_root' => $this->toolRoot,
            'mode' => $this->devClone ? 'dev-clone' : 'toolset',
            'app_root' => $this->appRoot,
            'config_file' => $this->configFile,
            'data_dir' => $this->dataDir,
            'store' => $this->store,
            'checks' => $this->checks,
            'docs' => $this->docs,
            'clones' => $this->clones,
            'clone_paths' => $this->clonePaths,
            'notes_url' => $this->notesUrl,
            'temp' => $this->tempRoot,
            'group' => $this->group,
            'writers' => $this->writers,
            'core_repo' => $this->coreRepo,
            'core_repo_private' => $this->coreRepoPrivate,
            'surfaces_repo' => $this->surfacesRepo,
            'surfaces_repo_private' => $this->surfacesRepoPrivate,
            'shared_repos' => $this->sharedRepos,
            'packs' => $this->packs,
            'core_mirror_fallback' => $this->coreMirrorFallback,
            'core_mirror' => $this->coreMirror,
            'chain_rounds' => $this->chainRounds,
            'chain_packages' => $this->chainPackages,
            'store_lock_timeout' => $this->storeLockTimeout,
            'build_jobs' => $this->buildJobs,
            'core_store' => $this->coreStore,
            'core_store_jobs' => $this->coreStoreJobs,
            'origins' => $this->origins,
        ];
    }

    private function writable(?string $path, string $what): string
    {
        if ($path === null) {
            throw new \RuntimeException("No $what folder: no Magento application root found. Pass --app-root, or set CODE_SURFACE_APP_ROOT or CODE_SURFACE_DATA.");
        }
        if ($this->dataDir !== null && str_starts_with($path . '/', $this->dataDir . '/')) {
            self::makeSharedDir($this->dataDir, $this->group);
            self::makeSharedDir($path, $this->group);
        }
        return $path;
    }

    /**
     * Creates (or repairs, when this process owns it) a folder that magento and ai can both write: group $gid
     * (the application root's group, e.g. www-data), setgid so everything below inherits that group, and g+w.
     * Magento's var/ is not setgid, so without this the folder would get the creating user's own group.
     */
    public static function makeSharedDir(string $dir, ?int $gid = null): void
    {
        $created = [];
        for ($d = $dir; !is_dir($d); $d = dirname($d)) {
            array_unshift($created, $d);
            if (dirname($d) === $d) {
                break;
            }
        }
        foreach ($created as $d) {
            if (!@mkdir($d, 02775) && !is_dir($d)) {
                throw new \RuntimeException("Cannot create $d");
            }
        }
        foreach (array_values(array_unique([...$created, $dir])) as $d) {
            if (fileowner($d) !== self::euid()) {
                continue; // not ours to change; doctor reports it
            }
            if ($gid !== null && filegroup($d) !== $gid) {
                @chgrp($d, $gid);
            }
            if ((fileperms($d) & 02070) !== 02070) {
                @chmod($d, (fileperms($d) & 0777) | 02070);
            }
            clearstatcache(true, $d);
        }
    }

    private static function euid(): int
    {
        return \CodeSurface\Support\TrustedCode::user();
    }

    /** @param list<int> $owners @return array<string, mixed> */
    private static function readConfig(string $file, array $owners): array
    {
        return ConfigFile::parse($file, \CodeSurface\Support\TrustedCode::read($file, $owners));
    }

    private static function abs(?string $path, string $cwd): ?string
    {
        if ($path === null) {
            return null;
        }
        $path = rtrim($path, '/');
        return str_starts_with($path, '/') ? $path : rtrim($cwd, '/') . '/' . $path;
    }
}
