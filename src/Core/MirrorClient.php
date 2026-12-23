<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * A composer repository of Magento packages (default: the Mage-OS public mirror). Metadata (`/p2/<name>.json`)
 * is cached in the data folder for a day; dists are downloaded to a temp file and checked against the checksum in
 * the metadata (of the same mirror: it guards against broken downloads, not against the mirror itself). The user agent is `code-surface/<version>`, nothing else.
 */
final class MirrorClient
{
    public const DEFAULT_URL = 'https://mirror.mage-os.org';
    public const TTL = 86400;
    /** Most bytes of a package archive, and of a metadata file. */
    private const MAX_DIST = 256 << 20;
    private const MAX_META = 64 << 20;

    /** @var array<string, list<array<string, mixed>>> */
    private array $meta = [];
    /** @var callable(string $url, ?string $saveTo): array{0: int, 1: string} */
    private $transport;

    public function __construct(public readonly string $baseUrl, private readonly ?string $cacheDir = null, private readonly int $timeout = 30, ?callable $transport = null)
    {
        $this->transport = $transport ?? $this->curl(...);
    }

    public static function userAgent(): string
    {
        return 'code-surface/' . \CodeSurface\App\ToolInfo::VERSION;
    }

    /** @return list<array<string, mixed>> every version entry of a package (composer 2 metadata, expanded) */
    public function versions(string $package): array
    {
        if (isset($this->meta[$package])) {
            return $this->meta[$package];
        }
        $cache = $this->cacheDir === null ? null : $this->cacheDir . '/' . str_replace('/', '~', $package) . '.json';
        $json = null;
        if ($cache !== null && is_file($cache) && filemtime($cache) > time() - self::TTL) {
            $json = (string) file_get_contents($cache);
        }
        if ($json === null) {
            [$status, $json] = ($this->transport)(rtrim($this->baseUrl, '/') . "/p2/$package.json", null);
            if ($status === 404) {
                return $this->meta[$package] = [];
            }
            if ($status !== 200) {
                throw new \RuntimeException("Core mirror {$this->baseUrl} answered $status for $package (set CODE_SURFACE_CORE_MIRROR or config core_mirror to another mirror)");
            }
            if ($cache !== null && (is_dir($this->cacheDir) || @mkdir($this->cacheDir, 02775, true))) {
                @file_put_contents($cache, $json);
            }
        }
        $data = json_decode($json, true);
        if (!is_array($data) || !isset($data['packages'][$package])) {
            throw new \RuntimeException("Core mirror {$this->baseUrl}: unreadable metadata for $package");
        }
        return $this->meta[$package] = self::expand($data['packages'][$package], ($data['minified'] ?? null) === 'composer/2.0');
    }

    /** @return array<string, mixed>|null the metadata entry of one version */
    public function entry(string $package, string $version): ?array
    {
        foreach ($this->versions($package) as $v) {
            if (($v['version'] ?? null) === $version) {
                return $v;
            }
        }
        return null;
    }

    /** Downloads a dist to $target and checks its sha1 against the metadata checksum. */
    public function download(string $url, ?string $shasum, string $target): void
    {
        if (parse_url($url, PHP_URL_HOST) !== parse_url($this->baseUrl, PHP_URL_HOST)) {
            throw new \RuntimeException("The mirror metadata names an archive on another host: $url");
        }
        [$status] = ($this->transport)($url, $target);
        if ($status !== 200 || !is_file($target)) {
            @unlink($target);
            throw new \RuntimeException("Core mirror download failed ($status): $url");
        }
        if ($shasum === null || $shasum === '') {
            @unlink($target);
            throw new \RuntimeException("No checksum in the mirror metadata for $url; refusing an unchecked download");
        }
        if (!hash_equals(strtolower($shasum), (string) sha1_file($target))) {
            @unlink($target);
            throw new \RuntimeException("Checksum mismatch for $url (metadata $shasum); download removed");
        }
    }

    /** Whether the mirror answers (doctor). */
    public function reachable(): bool
    {
        try {
            [$status] = ($this->transport)(rtrim($this->baseUrl, '/') . '/packages.json', null);
            return $status === 200;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    private static function expand(array $entries, bool $minified): array
    {
        if (!$minified) {
            return $entries;
        }
        $out = [];
        $prev = [];
        foreach ($entries as $e) {
            $cur = $prev;
            foreach ($e as $k => $v) {
                if ($v === '__unset') {
                    unset($cur[$k]);
                } else {
                    $cur[$k] = $v;
                }
            }
            $out[] = $prev = $cur;
        }
        return $out;
    }

    /** @return array{0: int, 1: string} */
    private function curl(string $url, ?string $saveTo): array
    {
        $scheme = str_starts_with($this->baseUrl, 'http://') ? 'http,https' : 'https';
        $limit = $saveTo !== null ? self::MAX_DIST : self::MAX_META;
        $h = curl_init($url);
        $fh = $saveTo !== null ? fopen($saveTo, 'wb') : null;
        curl_setopt_array($h, [
            CURLOPT_USERAGENT => self::userAgent(),
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $saveTo !== null ? max($this->timeout, 120) : $this->timeout,
            CURLOPT_FAILONERROR => false,
            // plain http only for a mirror configured that way, and never after a redirect from https
            CURLOPT_PROTOCOLS_STR => $scheme,
            CURLOPT_REDIR_PROTOCOLS_STR => $scheme,
            CURLOPT_NOPROGRESS => false,
            CURLOPT_XFERINFOFUNCTION => static fn ($h, int $total, int $loaded): int => max($total, $loaded) > $limit ? 1 : 0,
        ] + ($fh !== null ? [CURLOPT_FILE => $fh] : [CURLOPT_RETURNTRANSFER => true]));
        $body = curl_exec($h);
        $status = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        $error = curl_error($h);
        if ($fh !== null) {
            fclose($fh);
        }
        if ($body === false) {
            if ($saveTo !== null) {
                @unlink($saveTo);
            }
            throw new \RuntimeException("Core mirror {$this->baseUrl} not reachable: $error (set CODE_SURFACE_CORE_MIRROR or config core_mirror, or check the network)");
        }
        return [$status, $saveTo !== null ? '' : (string) $body];
    }
}
