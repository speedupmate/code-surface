<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Package\FileSelector;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\MaterialisedVersion;
use CodeSurface\Source\VersionSource;
use CodeSurface\Support\Paths;

/**
 * Magento core packages from a composer mirror (Mage-OS). Versions are product releases (2.4.9); the package
 * version in that release (101.2.9) comes from the product metadata. The dist zip is checked against the metadata
 * checksum, extracted into a temp folder outside the application and deleted with it after the build. Framework parts
 * (`magento/framework.app`) are cut from the framework after its own excludes are applied.
 *
 * For the shop's installed release, materialiseInstalled() gives the same package from `vendor/` so the build can
 * compare both (BuildPipeline verification).
 */
final class CoreMirrorSource implements CoreSource
{
    public function __construct(
        private readonly CoreVersions $versions,
        private readonly ?InstalledCore $installed,
        private readonly string $tempRoot,
        private readonly ?string $appRoot,
        private readonly PackageConfig $config,
    ) {
        if ($appRoot !== null && Paths::isInside((string) realpath($tempRoot), $appRoot)) {
            throw new \InvalidArgumentException("Temp root $tempRoot is inside the application root; refusing to unpack core packages there");
        }
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        $dist = $this->versions->dist($version, CorePackages::composerName($package));
        $temp = $this->tempRoot . '/code-surface-' . bin2hex(random_bytes(8));
        MaterialisedVersion::track($temp);
        try {
            if (!mkdir($temp . '/x', 0700, true)) {
                throw new \RuntimeException("Cannot create $temp");
            }
            $zip = $temp . '/dist.zip';
            $this->versions->mirror->download($dist['url'], $dist['shasum'], $zip);
            $z = new \ZipArchive();
            if ($z->open($zip) !== true || !$z->extractTo($temp . '/x')) {
                throw new \RuntimeException("Cannot unpack {$dist['url']}");
            }
            $z->close();
            unlink($zip);
            $root = self::packageRoot($temp . '/x');
            if (CorePackages::isPart($package)) {
                $root = self::cutPartWith($this->config, $package, $root, $temp . '/part');
            }
            self::assertFitsMemory($package, $version, $root);
        } catch (\Throwable $e) {
            Paths::removeDir($temp);
            MaterialisedVersion::untrack($temp);
            throw $e;
        }
        return new MaterialisedVersion($temp, $root, $package, $version, 'mage-os', (string) ($dist['shasum'] ?? ''), $dist['version'], [
            'mirror' => $this->versions->mirror->baseUrl,
            'package_version' => $dist['version'],
            'url' => $dist['url'],
        ]);
    }

    /** The package from the shop's vendor/ when $version is the installed release, else null. */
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
        $root = CorePackages::isPart($package) ? self::cutPartWith($this->config, $package, $pkg['path'], $temp . '/part') : $pkg['path'];
        return new MaterialisedVersion($temp, $root, $package, $version, 'vendor', '', $pkg['version'], ['package_version' => $pkg['version']]);
    }

    public function versions(): CoreReleases
    {
        return $this->versions;
    }

    public function installedVersion(): ?string
    {
        return $this->installed?->productVersion;
    }

    public function tags(): array
    {
        return $this->versions->productVersions();
    }

    public function file(string $tag, string $path): ?string
    {
        return null;
    }

    /**
     * A build must fit in PHP's memory_limit (Q8 memory rule). Peak memory measured on framework parts and modules is
     * 70-90x the PHP source size; the estimate is 16 MB + 90x, and a build above 80% of the limit is refused.
     */
    public static function assertFitsMemory(string $package, string $version, string $root, ?string $limit = null): void
    {
        $bytes = self::limitBytes($limit ?? (string) ini_get('memory_limit'));
        if ($bytes <= 0) {
            return; // unlimited
        }
        $php = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (str_ends_with((string) $f, '.php')) {
                $php += $f->getSize();
            }
        }
        $estimate = 16 * 1048576 + 90 * $php;
        if ($estimate > 0.8 * $bytes) {
            throw new \RuntimeException(sprintf('%s %s needs about %d MB to build (%.1f MB of PHP source); memory_limit is %s. Raise memory_limit (doctor shows it) or use a smaller framework part.',
                $package, $version, (int) ($estimate / 1048576), $php / 1048576, $limit ?? ini_get('memory_limit')));
        }
    }

    public static function limitBytes(string $limit): int
    {
        $limit = trim($limit);
        if ($limit === '' || $limit === '-1') {
            return -1;
        }
        $n = (int) $limit;
        return match (strtolower(substr($limit, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /** The package folder inside an unpacked dist: the zip root, or its single top folder. */
    private static function packageRoot(string $dir): string
    {
        if (is_file($dir . '/composer.json')) {
            return $dir;
        }
        $entries = array_values(array_diff(scandir($dir) ?: [], ['.', '..']));
        return count($entries) === 1 && is_dir($dir . '/' . $entries[0]) ? $dir . '/' . $entries[0] : $dir;
    }

    /** Copies one top-level namespace of the framework (excludes applied relative to the framework root). */
    public static function cutPartWith(PackageConfig $config, string $package, string $frameworkRoot, string $target): string
    {
        $selector = $config->selectorFor(CorePackages::FRAMEWORK);
        $name = substr($package, strlen(CorePackages::PART_PREFIX));
        $dir = null;
        if ($package !== CorePackages::ROOT_PART) {
            foreach (scandir($frameworkRoot) ?: [] as $e) {
                if (strtolower($e) === $name && is_dir($frameworkRoot . '/' . $e)) {
                    $dir = $e;
                }
            }
            if ($dir === null) {
                throw new \InvalidArgumentException("magento/framework has no namespace part '$name'");
            }
        }
        mkdir($target, 0700, true);
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($frameworkRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $rel = substr((string) $f, strlen($frameworkRoot) + 1);
            $inPart = $dir === null ? !str_contains($rel, '/') && str_ends_with($rel, '.php') : str_starts_with($rel, $dir . '/');
            if (!$inPart || $selector->isExcluded($rel)) {
                continue;
            }
            $dest = $target . '/' . ($dir === null ? $rel : substr($rel, strlen($dir) + 1));
            if (!is_dir(dirname($dest))) {
                mkdir(dirname($dest), 0700, true);
            }
            copy((string) $f, $dest);
        }
        return $target;
    }

    public static function forRuntime(\CodeSurface\Runtime\RuntimeConfig $rc): self
    {
        $mirror = new MirrorClient($rc->coreMirror, $rc->dataDir === null ? null : $rc->dataDir . '/core-meta');
        $installed = $rc->appRoot !== null && is_file($rc->appRoot . '/vendor/composer/installed.json') ? new InstalledCore($rc->appRoot) : null;
        return new self(new CoreVersions($mirror), $installed, (string) (realpath($rc->tempRoot) ?: $rc->tempRoot), $rc->appRoot, PackageConfig::load());
    }
}
