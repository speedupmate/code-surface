<?php

declare(strict_types=1);

namespace CodeSurface\Support;

/** A unified diff of two short texts, e.g. the versions of one function. */
final class LineDiff
{
    /**
     * @param list<string> $before
     * @param list<string> $after
     * @param int $beforeAt line number of the first line, in its file
     * @return list<string> hunks as in `diff -u`, without file names; empty when both are the same
     */
    public static function unified(array $before, array $after, int $beforeAt = 1, int $afterAt = 1, int $context = 3): array
    {
        $ops = self::ops($before, $after);
        $changed = array_keys(array_filter($ops, static fn (array $o): bool => $o[0] !== ' '));
        if ($changed === []) {
            return [];
        }
        $keep = [];
        foreach ($changed as $i) {
            for ($n = max(0, $i - $context); $n <= min(count($ops) - 1, $i + $context); $n++) {
                $keep[$n] = true;
            }
        }
        $out = [];
        $hunk = null;
        [$b, $a] = [$beforeAt, $afterAt];
        foreach ($ops as $n => [$op, $line]) {
            if (isset($keep[$n])) {
                $hunk ??= ['b' => $b, 'a' => $a, 'lines' => []];
                $hunk['lines'][] = $op . $line;
            } elseif ($hunk !== null) {
                array_push($out, ...self::hunk($hunk));
                $hunk = null;
            }
            $b += $op === '+' ? 0 : 1;
            $a += $op === '-' ? 0 : 1;
        }
        return $hunk === null ? $out : [...$out, ...self::hunk($hunk)];
    }

    /** @param array{b: int, a: int, lines: non-empty-list<string>} $hunk @return list<string> */
    private static function hunk(array $hunk): array
    {
        $old = count(array_filter($hunk['lines'], static fn (string $l): bool => $l[0] !== '+'));
        $new = count(array_filter($hunk['lines'], static fn (string $l): bool => $l[0] !== '-'));
        return ["@@ -{$hunk['b']},$old +{$hunk['a']},$new @@", ...$hunk['lines']];
    }

    /** @return list<array{0: ' '|'-'|'+', 1: string}> */
    private static function ops(array $x, array $y): array
    {
        $head = [];
        while ($x !== [] && $y !== [] && $x[0] === $y[0]) {
            $head[] = [' ', array_shift($x)];
            array_shift($y);
        }
        $tail = [];
        while ($x !== [] && $y !== [] && $x[count($x) - 1] === $y[count($y) - 1]) {
            array_unshift($tail, [' ', array_pop($x)]);
            array_pop($y);
        }
        [$n, $m] = [count($x), count($y)];
        if ($n * $m > 1_000_000) {
            // too long to line up: everything out, everything in
            return [...$head, ...array_map(static fn (string $l): array => ['-', $l], $x), ...array_map(static fn (string $l): array => ['+', $l], $y), ...$tail];
        }
        $common = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $common[$i][$j] = $x[$i] === $y[$j] ? $common[$i + 1][$j + 1] + 1 : max($common[$i + 1][$j], $common[$i][$j + 1]);
            }
        }
        $ops = [];
        for ($i = $j = 0; $i < $n || $j < $m;) {
            if ($i < $n && $j < $m && $x[$i] === $y[$j]) {
                $ops[] = [' ', $x[$i++]];
                $j++;
            } elseif ($j >= $m || ($i < $n && $common[$i + 1][$j] >= $common[$i][$j + 1])) {
                $ops[] = ['-', $x[$i++]];
            } else {
                $ops[] = ['+', $y[$j++]];
            }
        }
        return [...$head, ...$ops, ...$tail];
    }
}
