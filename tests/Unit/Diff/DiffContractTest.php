<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\Coverage;
use CodeSurface\Diff\DiffItem;
use CodeSurface\Diff\DiffReader;
use CodeSurface\Diff\DiffValidator;
use CodeSurface\Diff\Evidence;
use CodeSurface\Diff\InvalidDiff;
use CodeSurface\Diff\Severity;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Tests\Support\DiffContract;
use PHPUnit\Framework\TestCase;

final class DiffContractTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/diff-contract/diff.json';

    public function testRoundTripAndShuffle(): void
    {
        $doc = DiffContract::document();
        (new DiffValidator())->validate($doc);
        $json = $doc->encode();
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::FIXTURE, $json);
        }
        self::assertSame(file_get_contents(self::FIXTURE), $json);
        self::assertSame($json, DiffReader::fromJson($json)->encode());
        $doc->items = array_reverse($doc->items);
        $doc->requires = array_reverse($doc->requires);
        $doc->documentedOnly = array_reverse($doc->documentedOnly);
        self::assertSame($json, $doc->encode());
        $d = json_decode($json, true);
        self::assertSame(['added' => 1, 'by_severity' => ['additive' => 1, 'breaking' => 4, 'possibly-breaking' => 0], 'changed' => 1, 'removed' => 3], $d['counts']);
        self::assertSame(['covered' => 1, 'not-covered' => 1, 'unknown' => 1], $d['coverage']['verdicts']);
    }

    /** @return iterable<string, array{callable(\CodeSurface\Diff\DiffDocument): void, string}> */
    public static function invalid(): iterable
    {
        $first = static fn ($doc) => $doc->items[4];
        yield 'duplicate' => [static function ($doc) { $doc->items[] = $doc->items[0]; }, 'duplicate'];
        yield 'bad key' => [static function ($doc) { $doc->items[] = new DiffItem(Kind::di(), 'nope', ChangeType::Added, null, ['attributes' => [], 'source' => [], 'inherited_from' => null], [], ['reference' => Severity::Additive], [], ['x']); }, 'grammar'];
        yield 'presence' => [static function ($doc) { $doc->items[] = new DiffItem(Kind::di(), 'preference:global/X', ChangeType::Added, ['attributes' => [], 'source' => [], 'inherited_from' => null], null, [], ['reference' => Severity::Additive], [], ['x']); }, 'presence'];
        yield 'changed without changes' => [static function ($doc) use ($first) { $first($doc)->changes = []; }, 'without changes'];
        yield 'no impacts' => [static function ($doc) use ($first) { $first($doc)->impacts = []; }, 'without impacts'];
        yield 'coverage on additive' => [static function ($doc) { $doc->items[2]->coverage = new Coverage('unknown', 'x', []); }, 'additive'];
        yield 'covered without deciding evidence' => [static function ($doc) { $doc->items[0]->coverage = new Coverage('covered', 'x', [new Evidence('pattern', 'v1bc', 'r')], 'v1bc'); }, 'deciding evidence'];
        yield 'coverage without layer' => [static function ($doc) { $doc->coverageLayer = null; }, 'without a coverage layer'];
    }

    /** @param callable(\CodeSurface\Diff\DiffDocument): void $mutate */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
    public function testValidatorRejects(callable $mutate, string $message): void
    {
        $doc = DiffContract::document();
        $mutate($doc);
        $this->expectException(InvalidDiff::class);
        $this->expectExceptionMessage($message);
        (new DiffValidator())->validate($doc);
    }
}
