<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;

/** A theme folder: its area and code (from registration.php), and the theme of a rule pack it builds on (theme.xml, `<parent>`). */
final class Theme
{
    private const REGISTRATION = '~ComponentRegistrar::THEME\s*,\s*([\'"])([a-z_]+)/([A-Za-z0-9_-]+/[A-Za-z0-9_-]+)\1~';

    private function __construct(public readonly string $folder, public readonly string $area, public readonly string $code)
    {
    }

    public static function of(string $folder): ?self
    {
        return is_file("$folder/theme.xml") && preg_match(self::REGISTRATION, (string) @file_get_contents("$folder/registration.php"), $m) === 1
            ? new self($folder, $m[2], $m[3]) : null;
    }

    /**
     * The packages behind the nearest parent theme a rule pack knows: the theme itself first, then those whose templates it
     * shows. Empty when none of its parents is known.
     *
     * @return list<string>
     */
    public function parentPackages(?string $appRoot): array
    {
        $known = Packs::merge(static fn (Pack $p): array => $p->themes());
        $seen = [];
        for ($theme = $this; $theme !== null; $theme = self::find($appRoot, $theme->area, $parent)) {
            $parent = self::parentCode($theme->folder);
            if ($parent === null || isset($seen[$parent])) {
                return [];
            }
            if (isset($known["{$theme->area}/$parent"])) {
                return $known["{$theme->area}/$parent"];
            }
            $seen[$parent] = true;
        }
        return [];
    }

    private static function parentCode(string $folder): ?string
    {
        $xml = new \DOMDocument();
        $text = (string) @file_get_contents("$folder/theme.xml");
        // like every XML file of an extension: none with a DOCTYPE
        if ($text === '' || stripos($text, '<!DOCTYPE') !== false || !@$xml->loadXML($text, LIBXML_NONET)) {
            return null;
        }
        $code = trim((string) $xml->getElementsByTagName('parent')->item(0)?->textContent);
        return $code === '' ? null : $code;
    }

    /** A theme of the shop: in app/design, or installed with Composer. */
    private static function find(?string $appRoot, string $area, string $code): ?self
    {
        if ($appRoot === null || preg_match('~^[A-Za-z0-9_-]+/[A-Za-z0-9_-]+$~', $code) !== 1) {
            return null;
        }
        $folders = ["$appRoot/app/design/$area/$code"];
        foreach (self::installed($appRoot) as $p) {
            if (($p['type'] ?? '') === 'magento2-theme' && isset($p['install-path'])) {
                $folders[] = "$appRoot/vendor/composer/" . $p['install-path'];
            }
        }
        foreach ($folders as $f) {
            $theme = self::of($f);
            if ($theme !== null && $theme->area === $area && $theme->code === $code) {
                return $theme;
            }
        }
        return null;
    }

    /** The version of a package the shop has installed. */
    public static function installedVersion(?string $appRoot, string $package): ?string
    {
        foreach ($appRoot === null ? [] : self::installed($appRoot) as $p) {
            if (($p['name'] ?? null) === $package) {
                return (string) ($p['version'] ?? '') ?: null;
            }
        }
        return null;
    }

    /** @return list<array<string, mixed>> */
    private static function installed(string $appRoot): array
    {
        $data = json_decode((string) @file_get_contents("$appRoot/vendor/composer/installed.json"), true);
        return array_values(array_filter((array) (is_array($data) ? ($data['packages'] ?? $data) : []), 'is_array'));
    }
}
