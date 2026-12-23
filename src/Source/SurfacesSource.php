<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Store\SurfacesRepo;

/**
 * A package's versions as the surfaces repos hold them, for an instance with neither a clone nor the sources repo:
 * the versions with a ready-made snapshot, and each one's composer.json `require` (recorded in the snapshot). It has no
 * package code, so it cannot build a snapshot; every version it lists has one.
 */
final class SurfacesSource implements VersionSource
{
    /** @var list<string>|null */
    private ?array $tags = null;
    /** @var array<string, ?string> */
    private array $composer = [];

    public function __construct(private readonly SurfacesRepo $surfaces, private readonly string $package)
    {
    }

    public function available(): bool
    {
        return $this->tags() !== [];
    }

    public function tags(): array
    {
        if ($this->tags === null) {
            $tags = [];
            foreach ($this->surfaces->paths() as $p) {
                if (preg_match('~^' . preg_quote($this->package, '~') . '/(v?\d+(?:\.\d+){1,3})/surface\.json$~', $p, $m) === 1) {
                    $tags[] = $m[1];
                }
            }
            $this->tags = VersionSorter::sort($tags);
        }
        return $this->tags;
    }

    /** composer.json as far as known (name, version, require); files stored next to the snapshot (a rule pack's data files); else null. */
    public function file(string $tag, string $path): ?string
    {
        if ($path !== 'composer.json') {
            $file = $this->surfaces->path("{$this->package}/$tag/$path");
            return $file === null ? null : (string) file_get_contents($file);
        }
        if (!array_key_exists($tag, $this->composer)) {
            $file = $this->surfaces->path("{$this->package}/$tag/surface.json");
            $p = $file === null ? null : (json_decode((string) file_get_contents($file), true)['package'] ?? null);
            $this->composer[$tag] = $p === null ? null : json_encode(['name' => $p['name'], 'version' => $tag, 'require' => (object) $p['requires']], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        }
        return $this->composer[$tag];
    }

    public function materialise(string $package, string $version): MaterialisedVersion
    {
        throw new \RuntimeException("$package $version cannot be built: only its ready-made data is here (surfaces repos). "
            . (in_array($version, $this->tags(), true) ? 'It is read from there; building needs' : "They have no $version; other versions need")
            . ' the sources repos (docs/reference.md, Package sources) or a clone of the package.');
    }
}
