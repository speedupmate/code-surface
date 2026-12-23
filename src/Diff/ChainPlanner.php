<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Version\VersionOrder;

/**
 * Diff pairs of one release line, pre-release series, or the configured cross-line pairs.
 */
final class ChainPlanner
{
    /** @param array<string, list<array{0: string, 1: string}>> $pairs */
    public function __construct(private readonly array $pairs)
    {
    }

    public static function load(?string $file = null): self
    {
        return new self($file !== null ? require $file
            : Packs::merge(static fn (Pack $p): array => $p->diffPairs()));
    }

    /** @return list<string> packages with configured pairs */
    public function packages(): array
    {
        return array_map('strval', array_keys($this->pairs));
    }

    /**
     * @param list<string> $tags all tags of the package
     * @param string $line `pairs`, a stable line (`3.0`) or a pre-release series (`1.4.0-beta`)
     * @return list<array{0: string, 1: string}>
     */
    public function plan(string $package, array $tags, string $line): array
    {
        if ($line === 'pairs') {
            return array_values(array_filter($this->pairs[$package] ?? [], static fn (array $p): bool => in_array($p[0], $tags, true) && in_array($p[1], $tags, true)));
        }
        $members = array_values(array_filter(VersionOrder::sort($tags), static fn (string $t): bool => VersionOrder::line($t) === $line));
        $out = [];
        for ($i = 1; $i < count($members); $i++) {
            $out[] = [$members[$i - 1], $members[$i]];
        }
        return $out;
    }

    /** @param list<string> $tags @return list<string> distinct lines, version order of their first tag */
    public static function lines(array $tags): array
    {
        $out = [];
        foreach (VersionOrder::sort($tags) as $t) {
            $l = VersionOrder::line($t);
            if ($l !== null && !in_array($l, $out, true)) {
                $out[] = $l;
            }
        }
        return $out;
    }
}
