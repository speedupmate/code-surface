<?php

declare(strict_types=1);

namespace CodeSurface\Package;

/**
 * Reads composer.json and the Magento modules (registration.php, cross-checked with etc/module.xml)
 * of a materialised tree. Only selected files are considered, so test fixture modules are ignored.
 */
final class PackageMetadataReader
{
    private const THEME_REGISTRATION = '~ComponentRegistrar::register\(\s*(?:\\\\?Magento\\\\Framework\\\\Component\\\\)?ComponentRegistrar::THEME\s*,\s*([\'"])([a-z_]+)/([^\'"]+)\1\s*,\s*__DIR__\s*\)~';
    private const REGISTRATION = '~ComponentRegistrar::register\(\s*(?:\\\\?Magento\\\\Framework\\\\Component\\\\)?ComponentRegistrar::MODULE\s*,\s*([\'"])([A-Za-z0-9]+_[A-Za-z0-9]+)\1\s*,\s*__DIR__\s*\)~';

    /** @param list<string> $files selected tree-relative paths */
    public function read(string $root, array $files, string $version): PackageMetadata
    {
        $composer = [];
        if (in_array('composer.json', $files, true) || is_file($root . '/composer.json')) {
            $composer = json_decode((string) file_get_contents($root . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        }
        $requires = $composer['require'] ?? [];
        ksort($requires, SORT_STRING);

        $modules = [];
        foreach ($files as $f) {
            if (basename($f) !== 'registration.php') {
                continue;
            }
            $code = (string) file_get_contents($root . '/' . $f);
            if (preg_match(self::THEME_REGISTRATION, $code, $t) === 1) {
                array_push($modules, ...self::themeModules($files, dirname($f) === '.' ? '' : dirname($f), $t[2]));
                continue;
            }
            if (preg_match(self::REGISTRATION, $code, $m) !== 1) {
                continue;
            }
            $dir = dirname($f) === '.' ? '' : dirname($f);
            $moduleXml = $root . '/' . ($dir === '' ? '' : $dir . '/') . 'etc/module.xml';
            if (is_file($moduleXml)) {
                $xml = (string) file_get_contents($moduleXml);
                if (preg_match('~<module\b[^>]*\bname="([^"]+)"~', $xml, $x) === 1 && $x[1] !== $m[2]) {
                    throw new \RuntimeException("Module name mismatch in $f ({$m[2]}) and etc/module.xml ({$x[1]})");
                }
            }
            $modules[] = ['name' => $m[2], 'path' => $dir];
        }
        usort($modules, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        $seen = [];
        foreach ($modules as $mod) {
            if (isset($seen[$mod['path']])) {
                throw new \RuntimeException("Two modules at path '{$mod['path']}'");
            }
            $seen[$mod['path']] = true;
        }

        return new PackageMetadata(
            (string) ($composer['name'] ?? ''),
            (string) ($composer['type'] ?? ''),
            $version,
            array_map('strval', $requires),
            $modules,
        );
    }

    /**
     * A theme as virtual modules: each `Vendor_Module/` folder of the theme stands for that module's
     * `view/<area>/`, so `Magento_Checkout/templates/cart.phtml` is read as `view/frontend/templates/cart.phtml`
     * of `Magento_Checkout` and gets the key of the module template it overrides.
     *
     * @param list<string> $files
     * @return list<array{name: string, path: string, view_prefix: string}>
     */
    private static function themeModules(array $files, string $themeDir, string $area): array
    {
        $prefix = $themeDir === '' ? '' : $themeDir . '/';
        $names = [];
        foreach ($files as $f) {
            if (!str_starts_with($f, $prefix)) {
                continue;
            }
            $first = explode('/', substr($f, strlen($prefix)), 2);
            if (count($first) === 2 && preg_match('~^[A-Z][A-Za-z0-9]*_[A-Z][A-Za-z0-9]*$~', $first[0]) === 1) {
                $names[$first[0]] = true;
            }
        }
        $out = [];
        foreach (array_keys($names) as $name) {
            $out[] = ['name' => $name, 'path' => $prefix . $name, 'view_prefix' => 'view/' . $area . '/'];
        }
        return $out;
    }
}
