<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Pack\Packs;
use PHPUnit\Framework\TestCase;

/** Rule ids in docs/diff-rules.md == rule ids in code. */
final class RuleTableTest extends TestCase
{
    private const SPEC = __DIR__ . '/../../../../docs/diff-rules.md';
    /** Ids documented as "not an item" in the spec. */
    private const SPEC_ONLY = ['js-events.api.root-unscanned'];

    public function testSpecAndCodeHaveTheSameRuleIds(): void
    {
        $text = (string) file_get_contents(self::SPEC);
        $text = substr($text, (int) strpos($text, '## Severity Rules'));
        $spec = [];
        foreach (explode("\n", $text) as $line) {
            if (!str_starts_with($line, '| `')) {
                continue;
            }
            $cell = explode('|', $line)[1];
            preg_match_all('~`([^`]+)`~', $cell, $m);
            $first = null;
            foreach ($m[1] as $token) {
                if (str_contains($token, '*')) {
                    continue;
                }
                if ($first === null) {
                    $first = $token;
                    $spec[] = $token;
                    continue;
                }
                $kind = explode('.', $first)[0];
                $spec[] = substr_count($token, '.') >= 1 ? "$kind.$token" : substr($first, 0, strrpos($first, '.')) . ".$token";
            }
        }
        $spec = array_values(array_unique(array_diff($spec, self::SPEC_ONLY)));
        sort($spec);
        $code = RuleBook::default()->allRuleIds();
        foreach (Packs::missing() as $pack) {
            foreach (array_keys($pack['kinds']) as $kind) {
                $code = array_values(array_filter($code, static fn (string $id): bool => !str_starts_with($id, "$kind.generic."))); // the pack has its rules
            }
        }
        self::assertSame([], array_values(array_diff($spec, $code)), 'in docs/diff-rules.md but not in code');
        self::assertSame([], array_values(array_diff($code, $spec)), 'in code but not in docs/diff-rules.md');
        self::assertEmpty(array_filter($code, static fn (string $id) => str_contains($id, '.generic.')), 'generic fallback still in use');
    }
}
