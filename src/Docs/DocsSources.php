<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Source\GitReader;
use CodeSurface\Version\VersionOrder;

/**
 * Which doc entries apply to a diff.
 */
final class DocsSources
{
    public const INDEX_VERSION = 1;

    /** @var array<string, list<DocEntry>> */
    private array $cache = [];

    /**
     * @param array{packages: array<string, list<array<string, mixed>>>, verdicts?: array<string, array<string, string>>} $config
     */
    public function __construct(private readonly array $config, private readonly string $root)
    {
    }

    /** @param string $root the hyva-docs clone (RuntimeConfig::$docs) */
    public static function load(string $root): self
    {
        return new self([
            'packages' => Packs::merge(static fn (Pack $p): array => $p->docs()),
            'verdicts' => Packs::merge(static fn (Pack $p): array => $p->docVerdicts()),
        ], $root);
    }

    /** @return list<string> packages with upgrade note files */
    public static function documented(): array
    {
        return array_map('strval', array_keys(Packs::merge(static fn (Pack $p): array => $p->docs())));
    }

    /** @return array<string, string>|null heading => verdict of a note file whose entries carry coverage verdicts */
    public function verdicts(string $file): ?array
    {
        return $this->config['verdicts'][$file] ?? null;
    }

    public function available(): bool
    {
        return is_dir($this->root);
    }

    public function commit(): ?string
    {
        if (!is_dir($this->root . '/.git')) {
            return null;
        }
        return trim((new GitReader($this->root))->run('rev-parse', 'HEAD'));
    }

    /**
     * Entries that apply to a diff of $package from $from to $to.
     *
     * @return list<DocEntry>
     */
    public function entries(string $package, string $from, string $to, bool $crossesMajor): array
    {
        $out = [];
        foreach ($this->config['packages'][$package] ?? [] as $src) {
            $files = isset($src['glob']) ? $this->glob($src['glob']) : [$src['file']];
            foreach ($files as $file) {
                $entries = $this->parse($file);
                if ($entries === null) {
                    continue;
                }
                $scope = $src['scope'];
                if ($scope === 'major-change') {
                    if ($crossesMajor) {
                        array_push($out, ...$entries);
                    }
                    continue;
                }
                if ($scope === 'file-version') {
                    $v = self::fileVersion($file);
                    if ($v !== null && self::inRange($v, $from, $to)) {
                        array_push($out, ...$entries);
                    }
                    continue;
                }
                foreach ($entries as $e) {
                    $versions = self::headingVersions($e->heading[1] ?? '', $package, $src['heading_prefix'] ?? null);
                    foreach ($versions as $v) {
                        if (self::inRange($v, $from, $to)) {
                            $out[] = $e;
                            break;
                        }
                    }
                }
            }
        }
        return $out;
    }

    /** True when $file comes from a source marked `shared` for $package (it describes other packages too). */
    public function isShared(string $package, string $file): bool
    {
        foreach ($this->config['packages'][$package] ?? [] as $src) {
            if (($src['shared'] ?? false) !== true) {
                continue;
            }
            if (isset($src['glob']) ? fnmatch($src['glob'], $file, FNM_PATHNAME) : $src['file'] === $file) {
                return true;
            }
        }
        return false;
    }

    /** "from < v <= to" in version order. */
    public static function inRange(string $v, string $from, string $to): bool
    {
        return VersionOrder::compare($from, $v) < 0 && VersionOrder::compare($v, $to) <= 0;
    }

    /**
     * Versions named in a changelog heading such as "[3.0.0] - 2026-10-27" or "[1.3.16] and [3.0.2] - …".
     * A heading that starts with a package's word (Pack::noteHeadings()) applies to that package only, others to every other package.
     *
     * @return list<string>
     */
    public static function headingVersions(string $heading, string $package, ?string $prefix = null): array
    {
        if ($prefix !== null) {
            if (!str_starts_with(ltrim($heading), $prefix . ' ')) {
                return [];
            }
            \CodeSurface\Support\Regex::matchAll('~\[(\d[\w.\-]*)\]~', $heading, $m);
            return $m[1];
        }
        foreach (Packs::merge(static fn (Pack $p): array => $p->noteHeadings()) as $owner => $word) {
            if (str_starts_with(ltrim($heading), $word) !== ($package === $owner)) {
                return [];
            }
        }
        \CodeSurface\Support\Regex::matchAll('~\[(\d[\w.\-]*)\]~', $heading, $m);
        return $m[1];
    }

    /**
     * Version of an upgrade note from its file name: `upgrading-to-3.0.0.md` and `upgrading-to-1-5-7.md` (Hyvä
     * Theme writes dashes) give 3.0.0 and 1.5.7. Names with a suffix such as `upgrading-to-1-3-11-csp.md` belong
     * to a variant package and give null.
     */
    public static function fileVersion(string $file): ?string
    {
        if (preg_match('~upgrading-to-(.+)\.md$~', $file, $m) !== 1) {
            return null;
        }
        if (preg_match('~^\d+(-\d+){2}$~', $m[1]) === 1) {
            return str_replace('-', '.', $m[1]);
        }
        return preg_match('~^\d+(-\d+){2}-~', $m[1]) === 1 ? null : $m[1];
    }

    /** @return list<DocEntry>|null */
    private function parse(string $file): ?array
    {
        if (!isset($this->cache[$file])) {
            $path = $this->root . '/' . $file;
            if (!is_file($path)) {
                return null;
            }
            $this->cache[$file] = MarkdownSections::parse($file, (string) file_get_contents($path));
        }
        return $this->cache[$file];
    }

    /** @return list<string> */
    private function glob(string $pattern): array
    {
        $out = array_map(fn (string $p): string => substr($p, strlen($this->root) + 1), glob($this->root . '/' . $pattern) ?: []);
        sort($out, SORT_STRING);
        return $out;
    }
}
