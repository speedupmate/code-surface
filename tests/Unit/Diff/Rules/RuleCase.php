<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Differ;
use CodeSurface\Diff\DiffItem;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** Runs a from/to pair through the differ and returns the item for a key. */
abstract class RuleCase extends TestCase
{
    protected static function item(array $from, array $to, string $key, array $reqFrom = [], array $reqTo = []): ?DiffItem
    {
        $doc = (new Differ(RuleBook::default()))->diff(S::make('1', $from, $reqFrom), S::make('2', $to, $reqTo));
        foreach ($doc->items as $i) {
            if ($i->key === $key) {
                return $i;
            }
        }
        return null;
    }

    protected function assertRule(array $from, array $to, string $key, string $rule, string $severity, ?string $usage = null): DiffItem
    {
        $i = self::item($from, $to, $key);
        self::assertNotNull($i, "no diff item for $key");
        self::assertContains($rule, $i->rules, "$key rules: " . implode(', ', $i->rules));
        $actual = $usage === null ? $i->severity()->value : $i->impacts[$usage]->value;
        self::assertSame($severity, $actual, "$rule severity" . ($usage ? " ($usage)" : ''));
        return $i;
    }

    /** @param array<string, mixed> $rules @param iterable<array> $cases rule id at index 3 */
    protected static function uncovered(array $rules, iterable $cases): array
    {
        $covered = [];
        foreach ($cases as $c) {
            $covered[$c[3]] = true;
        }
        return array_values(array_diff(array_keys($rules), array_keys($covered)));
    }
}
