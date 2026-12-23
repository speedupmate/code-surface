<?php

declare(strict_types=1);

namespace CodeSurface\Package;

use CodeSurface\Snapshot\Obj;

final class PackageMetadata
{
    /**
     * @param array<string, string> $requires composer "require" of the package
     * @param list<array{name: string, path: string, view_prefix?: string}> $modules Magento modules, path relative to
     *        the package root ('' for the root); `view_prefix` (theme folders) is prepended to paths inside
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $version,
        public readonly array $requires,
        public readonly array $modules,
    ) {
    }

    /** Module whose root contains the path (longest match), or null. */
    public function moduleFor(string $path): ?array
    {
        $best = null;
        foreach ($this->modules as $m) {
            $prefix = $m['path'] === '' ? '' : $m['path'] . '/';
            if (str_starts_with($path, $prefix) && ($best === null || strlen($m['path']) > strlen($best['path']))) {
                $best = $m;
            }
        }
        return $best;
    }

    /** Path inside the module root, or null when the path is outside every module. */
    public function pathInModule(string $path): ?string
    {
        $m = $this->moduleFor($path);
        if ($m === null) {
            return null;
        }
        return ($m['view_prefix'] ?? '') . ($m['path'] === '' ? $path : substr($path, strlen($m['path']) + 1));
    }

    public function toObj(): Obj
    {
        $modules = $this->modules;
        usort($modules, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return new Obj([
            'modules' => array_map(static fn (array $m): Obj => new Obj($m), $modules),
            'name' => $this->name,
            'requires' => new Obj($this->requires),
            'type' => $this->type,
            'version' => $this->version,
        ]);
    }
}
