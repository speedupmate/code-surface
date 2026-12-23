<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreSources;
use CodeSurface\Core\InstalledCore;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\Sharing;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\GitReader;
use CodeSurface\Version\VersionOrder;

/**
 * The branches this instance wants from the shared repos on the host, from local facts only (no
 * network): the installed Magento release and the other end of its default core range (sources and surfaces
 * branches), the Mage-OS releases based on it (or the Magento base of an installed Mage-OS release), and for each installed Hyvä or Magewire package every stable version this instance knows (its clone's
 * tags, else the sources repo's branches): their surfaces branches hold snapshots only and are small, and any check
 * range resolves to versions among them. Sources branches of those packages are wanted where there is no clone.
 */
final class WantedBranches
{
    public const SOURCES = 'magento-sources';
    public const SURFACES = 'magento-surfaces';
    public const SURFACES_PRIVATE = 'hyva-surfaces-private';

    /** @return list<array{repo: string, branch: string}> sorted, unique */
    public static function compute(RuntimeConfig $rc): array
    {
        $config = PackageConfig::load();
        $out = [];
        $add = static function (string $repo, string $branch) use (&$out): void {
            $out["$repo $branch"] = ['repo' => $repo, 'branch' => $branch];
        };
        $installedFile = $rc->appRoot === null ? null : $rc->appRoot . '/vendor/composer/installed.json';
        if ($installedFile === null || !is_file($installedFile)) {
            return [];
        }
        $installed = new InstalledCore((string) $rc->appRoot);
        $release = $installed->productVersion;
        if ($release !== null) {
            $releases = [$release];
            $repo = CoreSources::forRuntime($rc, true, false);
            if ($repo->has($release)) {
                try {
                    $range = (new CoreRangeResolver($repo, $release))->resolve();
                    $releases = [$range->from, $range->to, $release];
                } catch (\InvalidArgumentException) {
                }
            }
            // The distributions' releases based on an installed Magento release, and the base of an installed one of theirs: `compare` answers "is this different in Mage-OS?" from their stored diffs (small: shared objects)
            foreach ($repo->productVersions() as $r) {
                $map = \CodeSurface\Core\Distributions::of($r) !== null ? $repo->distributionMap($r) : null;
                if ($map !== null && ($map->baseRelease === $release || ($r === $release && $map->baseRelease !== null && $repo->has($map->baseRelease)))) {
                    $releases[] = $r === $release ? (string) $map->baseRelease : $r;
                }
            }
            foreach (array_unique($releases) as $r) {
                $set = \CodeSurface\Core\Distributions::of($r) !== null ? $r : "magento-$r";
                $add(self::SOURCES, $set);
                $add(self::SURFACES, SurfacesBranch::name($set));
            }
        }
        $data = json_decode((string) file_get_contents($installedFile), true);
        $locator = \CodeSurface\App\AppContext::locatorOrNull($rc, $rc->appRoot);
        foreach ((array) (is_array($data) ? ($data['packages'] ?? $data) : []) as $p) {
            if (!is_array($p) || !isset($p['name'], $p['version'])) {
                continue;
            }
            $name = (string) $p['name'];
            $prefix = $config->sourcesBranch($name);
            if ($prefix === null) {
                continue;
            }
            $class = Sharing::of($name, $config);
            $suffix = Sharing::repoSuffix($class);
            if ($suffix === null) {
                continue;
            }
            $clone = null;
            try {
                $clone = $locator?->locate($name);
            } catch (\RuntimeException) {
            }
            $sourcesRepo = $class === Sharing::PRIVATE ? $rc->coreRepoPrivate : $rc->coreRepo;
            $tags = $clone !== null
                ? (new \CodeSurface\Source\LocalCloneSource($rc->appRoot))->tags($clone)
                : self::sourcesTags($sourcesRepo, $prefix);
            $versions = array_values(array_filter($tags, static fn (string $t): bool => VersionOrder::isStable($t)));
            $versions[] = (string) $p['version'];
            foreach (array_unique(array_filter($versions, static fn (string $v): bool => VersionOrder::normalize($v) !== null)) as $v) {
                $add((string) Sharing::surfacesRepo($class), SurfacesBranch::name("$prefix-$v"));
                if ($clone === null) {
                    $add(self::SOURCES . $suffix, "$prefix-$v");
                }
            }
        }
        ksort($out, SORT_STRING);
        return array_values($out);
    }

    /** The instance's copy of each repo (settings core_repo, core_repo_private, surfaces_repo, surfaces_repo_private). */
    public static function copyOf(string $repo, RuntimeConfig $rc): string
    {
        return match ($repo) {
            self::SOURCES => $rc->coreRepo,
            self::SOURCES . '-private' => $rc->coreRepoPrivate,
            self::SURFACES => $rc->surfacesRepo,
            self::SURFACES_PRIVATE => $rc->surfacesRepoPrivate,
            default => throw new \InvalidArgumentException("Unknown repo $repo"),
        };
    }

    /** The repo on the host (setting shared_repos): `<root>/<magento-sources|magento-surfaces>/<repo>.git`. */
    public static function hostPath(string $repo, RuntimeConfig $rc): string
    {
        return $rc->sharedRepos . '/' . (str_starts_with($repo, self::SOURCES) ? self::SOURCES : self::SURFACES) . "/$repo.git";
    }

    /** The command that fetches one branch into the instance's copy (run by the attach step on the host). */
    public static function fetchCommand(string $repo, string $branch, RuntimeConfig $rc): string
    {
        return sprintf("git --git-dir=%s fetch --quiet --no-tags --upload-pack='git -c safe.directory=* upload-pack' %s '+refs/heads/%s:refs/heads/%s'",
            self::copyOf($repo, $rc), self::hostPath($repo, $rc), $branch, $branch);
    }

    /** @return list<string> stable versions with a `<prefix>-<version>` branch in the sources repo */
    private static function sourcesTags(string $repo, string $prefix): array
    {
        if (!is_dir($repo)) {
            return [];
        }
        $out = [];
        foreach (array_filter(explode("\n", (string) (new GitReader($repo))->tryRun('for-each-ref', '--format=%(refname:short)', "refs/heads/$prefix-*"))) as $b) {
            $v = substr($b, strlen($prefix) + 1);
            if (preg_match('~^v?\d+(\.\d+){1,3}$~', $v) === 1) {
                $out[] = $v;
            }
        }
        return $out;
    }
}
