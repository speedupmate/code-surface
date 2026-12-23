<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Snapshot;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\ItemValidator;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Tests\Support\ContractItems;
use PHPUnit\Framework\TestCase;

final class ContractTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/contract/items.json';

    public function testEveryItemTypeIsCoveredAndValid(): void
    {
        $validator = new ItemValidator();
        $seen = [];
        foreach (ContractItems::all() as $item) {
            $validator->validate($item);
            $seen[$item->kind->value . ' ' . KeyGrammar::typeOf($item->kind, $item->key)] = true;
        }
        $validator->assertUnique(ContractItems::all());
        foreach (KeyGrammar::table() as $kind => $types) {
            foreach (array_keys($types) as $type) {
                self::assertArrayHasKey("$kind $type", $seen, "contract fixture lacks $kind $type");
            }
        }
        self::assertCount(10, Kind::ids());
    }

    public function testFixtureRoundTripsByteIdentically(): void
    {
        $encoded = self::encode(ContractItems::all());
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::FIXTURE, $encoded);
        }
        self::assertSame(file_get_contents(self::FIXTURE), $encoded);

        $decoded = array_map(Item::fromJson(...), json_decode($encoded, false, 512, JSON_THROW_ON_ERROR)->items);
        self::assertSame($encoded, self::encode($decoded));
    }

    public function testShuffledInputGivesIdenticalBytes(): void
    {
        $items = ContractItems::all();
        $expected = self::encode($items);
        mt_srand(7);
        for ($i = 0; $i < 5; $i++) {
            shuffle($items);
            self::assertSame($expected, self::encode($items));
        }
    }

    /** @param list<Item> $items */
    private static function encode(array $items): string
    {
        usort($items, Item::compare(...));
        return CanonicalJson::encode(['items' => array_map(static fn (Item $i): array => $i->toArray(), $items)]);
    }
}
