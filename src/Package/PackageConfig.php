<?php

declare(strict_types=1);

namespace CodeSurface\Package;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

final class PackageConfig
{
    /** @param array{default_excludes: list<string>, packages: array<string, array<string, mixed>>} $config */
    public function __construct(private readonly array $config)
    {
    }

    public static function load(?string $file = null): self
    {
        $config = require ($file ?? dirname(__DIR__, 2) . '/config/packages.php');
        if ($file === null) {
            $config['packages'] = Packs::merge(static fn (Pack $p): array => $p->packages()) + $config['packages'];
        }
        return new self($config);
    }

    public function selectorFor(string $package): FileSelector
    {
        $p = $this->config['packages'][$package] ?? [];
        $core = \CodeSurface\Core\CorePackages::isCore($package) ? ($this->config['core_extra_excludes'] ?? []) : [];
        return new FileSelector([...($p['excludes'] ?? $this->config['default_excludes']), ...($p['extra_excludes'] ?? []), ...$core]);
    }

    /** @return array<string, list<string>> class => lifecycle hook names the framework calls by name (all packages) */
    public function lifecycleHooks(): array
    {
        $out = [];
        foreach ($this->config['packages'] as $p) {
            foreach ($p['lifecycle_hooks'] ?? [] as $class => $hooks) {
                $out[strtolower($class)] = array_map('strtolower', $hooks);
            }
        }
        return $out;
    }

    /** Branch prefix of the package in the sources repo (`<prefix>-<version>`), or null. */
    public function sourcesBranch(string $package): ?string
    {
        $v = $this->config['packages'][$package]['sources_branch'] ?? null;
        return is_string($v) ? $v : null;
    }

    /** The package whose sources_branch is $prefix (the surfaces sets), or null. */
    public function packageForSourcesBranch(string $prefix): ?string
    {
        foreach ($this->config['packages'] as $name => $p) {
            if (($p['sources_branch'] ?? null) === $prefix) {
                return (string) $name;
            }
        }
        return null;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map('strval', array_keys($this->config['packages']));
    }

    /** The configured sharing class of a package (`public`, `private`), or null (Package\Sharing). */
    public function sharing(string $package): ?string
    {
        $v = $this->config['packages'][$package]['sharing'] ?? null;
        return is_string($v) ? $v : null;
    }

    public function publicUrl(string $package): ?string
    {
        return $this->config['packages'][$package]['public_url'] ?? null;
    }

    /**
     * The plain JS bundles that define a package's global API. When none of a root's is selected, js-events
     * records `api_root_unscanned:<root>`.
     *
     * @return array<string, list<string>> global object => globs
     */
    public function apiBundles(string $package): array
    {
        return $this->config['packages'][$package]['api_bundles'] ?? [];
    }
}
