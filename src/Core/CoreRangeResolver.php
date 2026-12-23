<?php

declare(strict_types=1);

namespace CodeSurface\Core;

use CodeSurface\Check\Range;
use CodeSurface\Version\ShortVersion;
use CodeSurface\Version\VersionOrder;

/**
 * The core range of a check. Without core_from/core_to:
 * - forward, when the installed release's line has newer releases: installed -> newest of the line, security
 *   releases included (2.4.7 -> 2.4.7-p10);
 * - backward, when the installed release is the newest of its line: newest release of the previous line ->
 *   installed (2.4.9 -> 2.4.8-p5..2.4.9), the upgrade that led here.
 * core_from/core_to override (direction `override`). Any release the core source knows works; no line is
 * hard-coded. Short versions resolve to the newest release of their line (`2.4` -> 2.4.9).
 */
final class CoreRangeResolver
{
    public function __construct(private readonly CoreReleases $versions, private readonly ?string $installed)
    {
    }

    public function resolve(?string $from = null, ?string $to = null): Range
    {
        $releases = $this->versions->productVersions();
        if ($from === null && $to === null && $this->installed !== null && in_array($this->installed, $releases, true)) {
            $i = $this->installed;
            $line = self::line($i);
            $newer = array_values(array_filter($releases, static fn (string $r): bool => self::line($r) === $line && self::compare($r, $i) > 0));
            if ($newer === []) {
                $older = array_values(array_filter($releases, static fn (string $r): bool => self::line($r) !== $line && self::compare($r, $i) < 0
                    && Distributions::same($r, $i)));
                usort($older, self::compare(...));
                if ($older !== []) {
                    $f = $older[count($older) - 1];
                    return new Range('magento/core', $f, $i, "$f -> installed $i (backward: $i is the newest release of the $line line, so the range is the upgrade from the newest release of the previous line, " . self::line($f) . ')', 'backward');
                }
            }
        }
        $f = $from === null ? ($this->installed ?? throw new \InvalidArgumentException('The installed Magento version is unknown (no magento/product-community-edition in vendor/composer/installed.json); pass core_from'))
            : $this->release($from, $releases, 'core_from');
        if (!in_array($f, $releases, true)) {
            throw new \InvalidArgumentException("Magento $f is not in the shared data (it has: " . (implode(', ', array_slice($releases, -12)) ?: 'no releases') . '); see README, Get started');
        }
        $line = self::line($f);
        $inLine = array_values(array_filter($releases, static fn (string $r): bool => self::line($r) === $line));
        // core_from in an older line than the installed release (2.4.8 on a 2.4.9 shop): the range ends at the installed
        // release, so the upgrade the shop actually made is covered; otherwise the newest release of core_from's line
        $toInstalled = $to === null && $from !== null && $this->installed !== null && in_array($this->installed, $releases, true)
            && self::line($this->installed) !== $line && self::compare($this->installed, $f) > 0
            && Distributions::same($this->installed, $f);
        $t = $to === null ? ($toInstalled ? $this->installed : $inLine[count($inLine) - 1]) : $this->release($to, $releases, 'core_to');
        if (self::compare($f, $t) >= 0) {
            $next = array_values(array_filter($releases, static fn (string $r): bool => self::compare($r, $f) > 0 && self::line($r) !== $line && Distributions::same($r, $f)));
            $suggest = $next === [] ? 'no newer release exists in the core source' : 'give core_to, e.g. ' . self::newestOfLine($releases, self::line($next[0])) . ' (next line)';
            throw new \InvalidArgumentException("Empty core range $f..$t: " . ($to === null ? "$f is the newest release of the $line line" : 'core_from must be older than core_to') . "; $suggest.");
        }
        $reason = ($from === null ? "installed $f" : "core_from $f") . " -> $t" . match (true) {
            $toInstalled => ' (the installed release, in a later line than core_from)',
            $to === null && $from === null => " (forward: newest release of the $line line, security releases included)",
            $to === null => " (newest release of the $line line, security releases included)",
            default => ' (core_to' . ($to !== $t ? " $to" : '') . ')',
        };
        return new Range('magento/core', $f, $t, $reason, $from === null && $to === null ? 'forward' : 'override');
    }

    /** `2.4.7-p10` -> `2.4.7` (security releases); a distribution's release by its own rule, e.g. `mageos-2.0.1` -> `mageos-2.0` */
    public static function line(string $release): string
    {
        $d = Distributions::of($release);
        if ($d !== null) {
            return $d->id() . '-' . $d->line(Distributions::version($release));
        }
        return preg_match('~^(\d+\.\d+\.\d+)~', $release, $m) === 1 ? $m[1] : $release;
    }

    /** Version order of release labels (a distribution's prefix ignored). */
    public static function compare(string $a, string $b): int
    {
        return VersionOrder::compare(Distributions::version($a), Distributions::version($b));
    }

    /** A release label from a full or short form (2.4.9, 2.4, mageos-4.2.0, mageos-4.2): compare. */
    public function releaseOf(string $v, string $name = 'release'): string
    {
        return $this->release($v, $this->versions->productVersions(), $name);
    }

    /** @param list<string> $releases */
    private function release(string $v, array $releases, string $name): string
    {
        if (in_array($v, $releases, true)) {
            return $v;
        }
        if (ShortVersion::isShort($v)) {
            return ShortVersion::resolve($v, array_values(array_filter($releases, static fn (string $r): bool => Distributions::of($r) === null)))[0];
        }
        $short = Distributions::version($v);
        if (Distributions::of($v) !== null && preg_match('~^\d+(\.\d+)?$~', $short) === 1) {
            $of = array_values(array_filter($releases, static fn (string $r): bool => Distributions::same($r, $v) && str_starts_with(Distributions::version($r) . '.', "$short.")));
            if ($of !== []) {
                return $of[count($of) - 1];
            }
        }
        throw new \InvalidArgumentException("$name=$v is not a Magento release in the core source");
    }

    /** @param list<string> $releases */
    private static function newestOfLine(array $releases, string $line): string
    {
        $in = array_values(array_filter($releases, static fn (string $r): bool => self::line($r) === $line));
        return $in[count($in) - 1];
    }
}
