<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\GitReader;
use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Support\Paths;
use CodeSurface\Version\VersionOrder;
use Symfony\Component\Process\Process;

/**
 * Magento core from the magento-sources repository (default core source): a read-only bare git repo of composer
 * installs, one orphan branch per release (`magento-2.4.9`, `mageos-4.2.0`) with composer.json, composer.lock and
 * vendor/. Releases come from the branches, package versions from the branch's composer.lock, package files from
 * `git archive <commit> vendor/<package>` into a temp folder. No checkout, no network; only GitReader's read-only
 * subcommands, through a GitView, which also reads the root-owned repo.
 *
 * Store packages keep their magento/* names (`magento/module-quote`, framework parts). On Mage-OS releases they are
 * served by the mage-os/* package that replaces them; the snapshot header records the distribution and package.
 */
final class CoreRepoSource implements CoreSource, CoreReleases, \CodeSurface\Source\CodeSearch
{
    /** @var array<string, string>|null release label => branch */
    private ?array $branches = null;
    /** @var array<string, array<string, array<string, mixed>>> release => composer name => lock entry */
    private array $locks = [];
    private readonly GitReader $git;

    public function __construct(
        public readonly string $repo,
        private readonly ?InstalledCore $installed,
        private readonly string $tempRoot,
        private readonly ?string $appRoot,
        private readonly PackageConfig $config,
    ) {
        if ($appRoot !== null && Paths::isInside((string) realpath($tempRoot), $appRoot)) {
            throw new \InvalidArgumentException("Temp root $tempRoot is inside the application root; refusing to unpack core packages there");
        }
        $this->git = new GitReader($repo);
    }

    public function available(): bool
    {
        return is_dir($this->repo) && $this->git->tryRun('rev-parse', '--git-dir') !== null;
    }

    /** @return array<string, string> release label => branch name */
    public function branches(): array
    {
        if ($this->branches !== null) {
            return $this->branches;
        }
        $this->branches = [];
        foreach (explode("\n", trim((string) $this->git->tryRun('for-each-ref', '--format=%(refname:short)', 'refs/heads'))) as $b) {
            if (preg_match('~^magento-(\d+\.\d+\.\d+(?:-p\d+)?)$~', $b, $m) === 1) {
                $this->branches[$m[1]] = $b;
            } elseif (Distributions::of($b)?->isRelease(Distributions::version($b)) === true) {
                $this->branches[$b] = $b;
            }
        }
        return $this->branches;
    }

    public function has(string $release): bool
    {
        return isset($this->branches()[$release]);
    }

    public function productVersions(): array
    {
        return Distributions::sort(array_map('strval', array_keys($this->branches())));
    }

    public function packageVersion(string $release, string $package): ?string
    {
        $entry = $this->lockEntry($release, CorePackages::composerName($package));
        return $entry === null ? null : (string) $entry['version'];
    }

    public function versions(): CoreReleases
    {
        return $this;
    }

    public function installedVersion(): ?string
    {
        return $this->installed?->productVersion;
    }

    public function tags(): array
    {
        return $this->productVersions();
    }

    public function file(string $tag, string $path): ?string
    {
        return null;
    }

    public function code(string $package, string $version, string $path): ?string
    {
        $folder = $this->folder($package, $version);
        return $folder === null ? null : $this->git->tryRun('show', "refs/heads/{$this->branches()[$version]}:$folder/$path");
    }

    public function filesWith(string $package, string $version, string $word): array
    {
        $folder = $this->folder($package, $version);
        $files = $folder === null ? [] : $this->git->filesWith("refs/heads/{$this->branches()[$version]}", $word, $folder);
        return $package === CorePackages::ROOT_PART ? array_values(array_filter($files, static fn (string $f): bool => !str_contains($f, '/'))) : $files;
    }

    /** Where a release's branch has the code of a store package; null when the release is not here or lacks it. */
    private function folder(string $package, string $release): ?string
    {
        if (!isset($this->folders["$package $release"])) {
            $name = $this->available() && isset($this->branches()[$release]) ? ($this->lockEntry($release, CorePackages::composerName($package))['name'] ?? null) : null;
            $folder = $name === null ? null : "vendor/$name";
            if ($folder !== null && CorePackages::isPart($package) && $package !== CorePackages::ROOT_PART) {
                // the part's name is that of its folder in lower case
                $folders = explode("\n", trim((string) $this->git->tryRun('ls-tree', '-d', '--name-only', "refs/heads/{$this->branches()[$release]}", "$folder/")));
                $folder = array_values(array_filter($folders, static fn (string $f): bool => strtolower(basename($f)) === substr($package, strlen(CorePackages::PART_PREFIX))))[0] ?? null;
            }
            $this->folders["$package $release"] = (string) $folder;
        }
        return $this->folders["$package $release"] === '' ? null : $this->folders["$package $release"];
    }

    /** @var array<string, string> `package release` => folder, empty without one */
    private array $folders = [];

    public function commit(string $release): string
    {
        $branch = $this->branches()[$release] ?? throw new \InvalidArgumentException("Release $release is not in the core repo");
        return trim($this->git->run('rev-parse', "refs/heads/$branch^{commit}"));
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        $composer = CorePackages::composerName($package);
        $entry = $this->lockEntry($version, $composer)
            ?? throw new \InvalidArgumentException("$composer is not part of release $version in the core repo");
        $name = (string) $entry['name'];
        $commit = $this->commit($version);
        if (trim((string) $this->git->tryRun('ls-tree', '-d', '--name-only', $commit, "vendor/$name")) === '') {
            throw new \RuntimeException("The core repo's $version branch has no vendor/$name");
        }
        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($temp);
        try {
            mkdir($temp . '/x', 0700, true);
            $this->git->run('archive', '--format=tar', '-o', "$temp/p.tar", $commit, "vendor/$name");
            (new Process(['tar', '-xf', "$temp/p.tar", '-C', "$temp/x"]))->setTimeout(300)->mustRun();
            unlink("$temp/p.tar");
            $root = "$temp/x/vendor/$name";
            if (CorePackages::isPart($package)) {
                $root = CoreMirrorSource::cutPartWith($this->config, $package, $root, $temp . '/part');
            }
            CoreMirrorSource::assertFitsMemory($package, $version, $root);
        } catch (\Throwable $e) {
            Paths::removeDir($temp);
            MaterialisedVersion::untrack($temp);
            throw $e;
        }
        return new MaterialisedVersion($temp, $root, $package, $version, 'magento-sources', $commit, (string) $entry['version'], [
            'branch' => $this->branches()[$version],
            'distribution' => Distributions::idOf($version),
            'package' => $name,
            'package_version' => (string) $entry['version'],
            'repo' => 'magento-sources',
        ]);
    }

    public function installed(): ?InstalledCore
    {
        return $this->installed;
    }

    public function materialiseInstalled(string $package, string $version): ?MaterialisedVersion
    {
        if ($this->installed === null || $this->installed->productVersion !== $version) {
            return null;
        }
        $pkg = $this->installed->package(CorePackages::composerName($package));
        if ($pkg === null || !is_dir($pkg['path'])) {
            return null;
        }
        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        mkdir($temp, 0700, true);
        MaterialisedVersion::track($temp);
        $root = CorePackages::isPart($package) ? CoreMirrorSource::cutPartWith($this->config, $package, $pkg['path'], $temp . '/part') : $pkg['path'];
        return new MaterialisedVersion($temp, $root, $package, $version, 'vendor', '', $pkg['version'], ['package_version' => $pkg['version']]);
    }

    /**
     * The composer.lock entry serving a magento/* name in a release: the package itself, or (Mage-OS) the package
     * whose `replace` lists it.
     *
     * @return array<string, mixed>|null
     */
    /**
     * The store packages of a release (every package of the release): Magento modules, the other magento/*
     * packages with code under `Magento\` (framework-amqp, services-connector, …), and the framework parts of
     * magento/framework (one per top-level namespace, plus the root part). Open-source only: what the lock holds.
     *
     * @return list<string>
     */
    public function storePackages(string $release): array
    {
        $this->lockEntry($release, '');
        $map = $this->maps[$release] ?? null;
        $out = [];
        foreach ($this->locks[$release] as $name => $p) {
            // Magento: the package itself; Mage-OS: the magento/* name its mage-os/* package stands for
            $own = $map === null ? $p['name'] === $name : $map->provider($name) === $p['name'];
            if (!$own || !str_starts_with($name, 'magento/') || $name === CorePackages::FRAMEWORK) {
                continue; // replaced names; non-magento packages; the framework comes as parts
            }
            $magentoCode = array_filter(array_keys((array) ($p['autoload']['psr-4'] ?? [])), static fn (string $ns): bool => str_starts_with($ns, 'Magento\\'));
            if (str_starts_with($name, 'magento/module-') || $magentoCode !== []) {
                $out[] = $name;
            }
        }
        if (isset($this->locks[$release][CorePackages::FRAMEWORK])) {
            $commit = $this->commit($release);
            $framework = (string) $this->locks[$release][CorePackages::FRAMEWORK]['name']; // mage-os/framework in Mage-OS
            foreach (array_filter(explode("\n", (string) $this->git->tryRun('ls-tree', '-d', '--name-only', $commit . ":vendor/$framework"))) as $dir) {
                $out[] = CorePackages::PART_PREFIX . strtolower($dir);
            }
            $out[] = CorePackages::ROOT_PART;
        }
        $out = array_values(array_unique($out));
        sort($out, SORT_STRING);
        return $out;
    }

    public function lockEntry(string $release, string $composerName): ?array
    {
        if (!isset($this->locks[$release])) {
            $branch = $this->branches()[$release] ?? throw new \InvalidArgumentException("Release $release is not in the core repo");
            $lock = json_decode((string) $this->git->tryRun('show', "refs/heads/$branch:composer.lock"), true);
            $byName = [];
            foreach ((array) ($lock['packages'] ?? []) as $p) {
                if (isset($p['name'], $p['version'])) {
                    $byName[$p['name']] = $p;
                }
            }
            foreach ($byName as $name => $p) {
                foreach (array_keys((array) ($p['replace'] ?? [])) as $replaced) {
                    $byName[$replaced] ??= $p;
                }
            }
            $distribution = Distributions::of($release);
            if ($distribution !== null) {
                // Its packages under the magento/* names they stand for (replace, else the name rule)
                $this->maps[$release] = $distribution->map($release, (array) $lock);
                foreach ($this->maps[$release]->map as $magento => $own) {
                    if (isset($byName[$own])) {
                        $byName[$magento] ??= $byName[$own];
                    }
                }
            }
            $this->locks[$release] = $byName;
        }
        return $this->locks[$release][$composerName] ?? null;
    }

    /**
     * The namespaces of every package a release installs, also under the names it replaces.
     *
     * @return array<string, list<string>>
     */
    public function namespaces(string $release): array
    {
        $this->lockEntry($release, '');
        return array_map(static fn (array $p): array => array_map(strval(...), [...array_keys((array) ($p['autoload']['psr-4'] ?? [])), ...array_keys((array) ($p['autoload']['psr-0'] ?? []))]), $this->locks[$release]);
    }

    /** @var array<string, DistributionMap> */
    private array $maps = [];

    /** The map of a distribution's release, or null for a Magento release. */
    public function distributionMap(string $release): ?DistributionMap
    {
        if (Distributions::of($release) === null) {
            return null;
        }
        $this->lockEntry($release, '');
        return $this->maps[$release] ?? null;
    }

    /** @return array<string, string> line => newest release (doctor) */
    public function newestPerLine(): array
    {
        $out = [];
        foreach ($this->productVersions() as $r) {
            $out[CoreRangeResolver::line($r)] = $r;
        }
        return $out;
    }
}
