<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Store\StoreCatalog;
use CodeSurface\Version\VersionOrder;

/**
 * The check reports of this instance for the Compatibility panel: one entry per check.json with its
 * time (file mtime, so check.json stays deterministic) and whether it is stale against the current generation.
 */
final class CheckList
{
    public function __construct(private readonly string $checksDir, private readonly StoreCatalog $catalog)
    {
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $extensionPath = null, ?string $package = null): array
    {
        $out = [];
        foreach ($this->reports() as $file) {
            $r = json_decode((string) file_get_contents($file), true);
            if (!is_array($r) || !isset($r['package'], $r['from'], $r['to'], $r['extension'])) {
                continue;
            }
            if (($extensionPath !== null && rtrim($extensionPath, '/') !== $r['extension']['path']) || ($package !== null && $package !== $r['package'])) {
                continue;
            }
            [$stale, $reason] = $this->staleness($r);
            $out[] = [
                'extension' => $r['extension'],
                'package' => $r['package'],
                'from' => $r['from'],
                'to' => $r['to'],
                'format_version' => $r['format_version'] ?? null,
                'report' => $file,
                'checked_at' => gmdate('Y-m-d\TH:i:s\Z', (int) filemtime($file)),
                'counts' => $r['counts'],
                'stale' => $stale,
                'stale_reason' => $reason,
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['extension']['path'], $b['extension']['path'])
            ?: strcmp($a['package'], $b['package'])
            ?: VersionOrder::compare($a['from'], $b['from'])
            ?: VersionOrder::compare($a['to'], $b['to']));
        return $out;
    }

    /** @return array{0: bool, 1: ?string} */
    private function staleness(array $r): array
    {
        $diff = $this->catalog->diffDir($r['package'], $r['from'], $r['to']) . '/diff.json';
        if (!is_file($diff)) {
            return [true, 'diff-missing'];
        }
        return hash_file('sha256', $diff) === ($r['diff_sha256'] ?? null) ? [false, null] : [true, 'diff-changed'];
    }

    /** @return list<string> */
    private function reports(): array
    {
        if (!is_dir($this->checksDir)) {
            return [];
        }
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->checksDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if ($f->getFilename() === 'check.json') {
                $out[] = (string) $f;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }
}
