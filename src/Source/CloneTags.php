<?php

declare(strict_types=1);

namespace CodeSurface\Source;

use CodeSurface\Version\VersionOrder;

/**
 * Compares a clone's stable release tags with its remote's (pre-releases such as 1.3.1000-beta1 ignored). Range
 * starts depend on the newest tag of each major.minor line (^1.3 starts at the newest 1.3.x), so a clone
 * that lacks 1.3.17 but has 3.0.3 is stale where it matters. The last remote answer per clone is cached in the data
 * folder (`remote-tags.json`), so check reports can name the remote's tags without asking the network.
 */
final class CloneTags
{
    /** @param list<string> $tags @return list<string> stable tags in version order */
    public static function stable(array $tags): array
    {
        return VersionOrder::sort(array_values(array_unique(array_filter($tags, VersionOrder::isStable(...)))));
    }

    public static function lineOf(string $tag): string
    {
        return implode('.', array_slice(explode('.', ltrim($tag, 'v')), 0, 2));
    }

    /** @param list<string> $tags @return array<string, string> line => newest stable tag of that line */
    public static function newestPerLine(array $tags): array
    {
        $out = [];
        foreach (self::stable($tags) as $t) {
            $out[self::lineOf($t)] = $t; // sorted ascending: the last one wins
        }
        return $out;
    }

    /**
     * @param list<string> $local
     * @param list<string> $remote
     * @return array{missing: list<string>, lines: array<string, array{local: ?string, remote: string}>} stable remote
     *         tags the clone lacks, and the lines whose newest tag differs (or that the clone lacks entirely)
     */
    public static function compare(array $local, array $remote): array
    {
        $missing = array_values(array_diff(self::stable($remote), self::stable($local)));
        $l = self::newestPerLine($local);
        $lines = [];
        foreach (self::newestPerLine($remote) as $line => $newest) {
            if (($l[$line] ?? null) !== $newest) {
                $lines[$line] = ['local' => $l[$line] ?? null, 'remote' => $newest];
            }
        }
        uksort($lines, VersionOrder::compare(...));
        return ['missing' => VersionOrder::sort($missing), 'lines' => $lines];
    }

    /**
     * Source info for a check report: the overall newest local tag, and for the lines of the range's ends the
     * newest local tag next to the remote's when known.
     *
     * @param list<string> $local
     * @param list<string>|null $remote cached remote tags, or null when unknown
     * @return array<string, mixed>
     */
    public static function sourceInfo(string $kind, array $local, ?array $remote, ?string $remoteCheckedAt, string $from, string $to): array
    {
        $stable = self::stable($local);
        $l = self::newestPerLine($local);
        $r = $remote === null ? null : self::newestPerLine($remote);
        $lines = [];
        foreach (array_unique([self::lineOf($from), self::lineOf($to)]) as $line) {
            $lines[$line] = ['local' => $l[$line] ?? null, 'remote' => $r === null ? null : ($r[$line] ?? null)];
        }
        $behind = $r !== null && array_filter($lines, static fn (array $x): bool => $x['remote'] !== null && $x['remote'] !== $x['local']) !== [];
        return [
            'behind_remote' => $r === null ? null : $behind,
            'kind' => $kind,
            'lines' => $lines,
            'newest_tag' => $stable === [] ? null : $stable[count($stable) - 1],
            'remote_checked_at' => $r === null ? null : $remoteCheckedAt,
        ];
    }

    /** @return array{tags: list<string>, checked_at: string}|null */
    public static function cached(?string $dataDir, string $clone): ?array
    {
        $file = $dataDir === null ? null : $dataDir . '/remote-tags.json';
        if ($file === null || !is_file($file)) {
            return null;
        }
        $all = json_decode((string) file_get_contents($file), true);
        $entry = is_array($all) ? ($all[realpath($clone) ?: $clone] ?? null) : null;
        return is_array($entry) && isset($entry['tags'], $entry['checked_at']) ? $entry : null;
    }

    /** @param list<string> $tags */
    public static function remember(?string $dataDir, string $clone, array $tags): void
    {
        if ($dataDir === null || !is_dir($dataDir) || !is_writable($dataDir)) {
            return;
        }
        $file = $dataDir . '/remote-tags.json';
        $all = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $all[realpath($clone) ?: $clone] = ['checked_at' => gmdate('Y-m-d\TH:i:s\Z'), 'tags' => self::stable($tags)];
        ksort($all);
        $tmp = $file . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n") !== false) {
            rename($tmp, $file);
        }
    }
}
