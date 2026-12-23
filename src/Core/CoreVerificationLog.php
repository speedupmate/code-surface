<?php

declare(strict_types=1);

namespace CodeSurface\Core;

/**
 * Results of the vendor/ verification of core snapshots of the installed release (`<data>/core-verification.json`),
 * shown by doctor and in check answers: `match`, `version-differs` (installed at another version than the release
 * pins) or `mismatch` (same version, items differ: a patched vendor/).
 */
final class CoreVerificationLog
{
    /** @param ?string $snapshotSha the verified snapshot (shared core store); null for a local build's own check */
    public static function recordVersionDiffers(string $package, string $version, string $installed, string $release, ?string $dataDir, ?string $snapshotSha = null): void
    {
        self::write($package, $version, ['installed_version' => $installed, 'release_version' => $release, 'result' => 'version-differs'] + ($snapshotSha === null ? [] : ['snapshot_sha256' => $snapshotSha]), $dataDir);
    }

    /**
     * Whether a log entry covers this snapshot: an entry for its sha256, or a local build's own entry (written when this
     * instance built the snapshot, which had no sha yet) for a snapshot from this instance's store.
     *
     * @param array<string, string>|null $entry
     */
    public static function covers(?array $entry, string $snapshotSha, bool $localSnapshot): bool
    {
        if ($entry === null) {
            return false;
        }
        return isset($entry['snapshot_sha256']) ? $entry['snapshot_sha256'] === $snapshotSha : $localSnapshot;
    }

    /** One sentence for an entry, as answers and doctor show it. @param array<string, string> $entry */
    public static function describe(array $entry): string
    {
        return match ($entry['result'] ?? '') {
            'match' => 'matches vendor/',
            'version-differs' => "installed version differs from the release (installed {$entry['installed_version']}, release {$entry['release_version']})",
            'mismatch' => 'patched vendor (same version as the release, but the code differs)',
            default => 'unverified',
        };
    }

    public static function record(string $package, string $version, bool $ok, string $mirrorSha, string $vendorSha, ?string $dataDir, ?string $snapshotSha = null): void
    {
        self::write($package, $version, ['mirror_items_sha256' => $mirrorSha, 'result' => $ok ? 'match' : 'mismatch', 'vendor_items_sha256' => $vendorSha] + ($snapshotSha === null ? [] : ['snapshot_sha256' => $snapshotSha]), $dataDir);
    }

    /** @param array<string, string> $entry */
    private static function write(string $package, string $version, array $entry, ?string $dataDir): void
    {
        $dir = $dataDir;
        if ($dir === null || !is_dir($dir) || !is_writable($dir)) {
            return;
        }
        $all = self::read($dir);
        $all["$package@$version"] = ['checked_at' => gmdate('Y-m-d\TH:i:s\Z')] + $entry;
        ksort($all["$package@$version"]);
        ksort($all);
        $tmp = "$dir/core-verification.json.tmp-" . bin2hex(random_bytes(4));
        file_put_contents($tmp, json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        rename($tmp, "$dir/core-verification.json");
    }

    /** @return array<string, array<string, string>> */
    public static function read(?string $dataDir): array
    {
        $dir = $dataDir;
        $file = $dir === null ? null : "$dir/core-verification.json";
        return $file !== null && is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
    }
}
