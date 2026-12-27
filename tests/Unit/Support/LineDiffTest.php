<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Support;

use CodeSurface\Support\LineDiff;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class LineDiffTest extends TestCase
{
    /** @return array<string, array{0: string, 1: string}> one letter per line */
    public static function texts(): array
    {
        return ['same' => ['abc', 'abc'], 'one line' => ['abcdefghij', 'abcdXfghij'], 'two hunks' => ['abcdefghijklmnop', 'aXcdefghijklmnYp'],
            'added' => ['abc', 'abXYc'], 'removed' => ['abXYc', 'abc'], 'all new' => ['', 'ab'], 'all gone' => ['ab', ''], 'moved' => ['abcdef', 'cdefab'], 'first and last' => ['abcdefghijk', 'XbcdefghijY']];
    }

    /** Applied with `patch`, the diff turns the old text into the new one. */
    #[DataProvider('texts')]
    public function testDiffAppliesWithPatch(string $x, string $y): void
    {
        [$x, $y] = [$x === '' ? [] : str_split($x), $y === '' ? [] : str_split($y)];
        $diff = LineDiff::unified($x, $y);
        if ($x === $y) {
            self::assertSame([], $diff);
            return;
        }
        // for an empty side `diff` counts from line 0
        $diff[0] = str_replace(['-1,0 ', '+1,0 '], ['-0,0 ', '+0,0 '], $diff[0]);
        $file = (string) tempnam(sys_get_temp_dir(), 'code-surface-diff');
        try {
            file_put_contents($file, implode('', array_map(static fn (string $l): string => "$l\n", $x)));
            (new Process(['git', 'apply', '--unsafe-paths', '--directory=' . dirname($file), '-'], dirname($file), null, "--- a/" . basename($file) . "\n+++ b/" . basename($file) . "\n" . implode("\n", $diff) . "\n"))->mustRun();
            self::assertSame(implode('', array_map(static fn (string $l): string => "$l\n", $y)), (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testLineNumbersOfTheFile(): void
    {
        self::assertSame(['@@ -21,3 +31,3 @@', ' b', '-c', '+X', ' d'], LineDiff::unified(['a', 'b', 'c', 'd', 'e'], ['a', 'b', 'X', 'd', 'e'], 20, 30, 1));
    }
}
