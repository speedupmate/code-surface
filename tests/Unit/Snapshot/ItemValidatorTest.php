<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Snapshot;

use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\InvalidItem;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\ItemValidator;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\KeyGrammar;
use CodeSurface\Snapshot\SourceLocation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ItemValidatorTest extends TestCase
{
    /** @return iterable<string, array{string, string, ?string}> */
    public static function keys(): iterable
    {
        yield 'class' => ['php-api', 'class:Acme\\Demo\\Thing', 'class'];
        yield 'class leading backslash' => ['php-api', 'class:\\Acme\\Thing', null];
        yield 'method' => ['php-api', 'method:Acme\\Thing::init', 'method'];
        yield 'method with parens' => ['php-api', 'method:Acme\\Thing::init()', null];
        yield 'property' => ['php-api', 'property:Acme\\Thing::$name', 'property'];
        yield 'property without $' => ['php-api', 'property:Acme\\Thing::name', null];
        yield 'layout element' => ['layout', 'element:frontend/acme_page_index_index/referenceBlock:acme.main~2', 'element:referenceBlock'];
        yield 'layout element bad area' => ['layout', 'element:mobile/h/block:x', null];
        yield 'layout unknown op' => ['layout', 'element:frontend/h/action:x', null];
        yield 'template' => ['templates', 'template:frontend/Acme_Demo::thing/some-code.phtml', 'template'];
        yield 'template no module' => ['templates', 'template:frontend/coupon-code.phtml', null];
        yield 'magewire out' => ['magewire', 'out:Acme\\C@dispatchBrowserEvent:saved', 'out'];
        yield 'magewire out bad via' => ['magewire', 'out:Acme\\C@fire:saved', null];
        yield 'js dispatch pattern' => ['js-events', 'dispatch:acme:step:*', 'dispatch'];
        yield 'js api' => ['js-events', 'api:hyvaCheckout.orchard.collect', 'api'];
        yield 'config field' => ['config', 'field:a/b/c', 'field'];
        yield 'config field too short' => ['config', 'field:a/b', null];
        yield 'config default store' => ['config', 'default:stores/default/a/b/c', 'default'];
        yield 'di argument nested' => ['di', 'argument:frontend/Acme\\T/arg/item/sub', 'argument'];
        yield 'di plugin' => ['di', 'plugin:global/Acme\\T/acme_p', 'plugin'];
        yield 'kind of a rule pack that is not loaded' => ['hyva-checkout', 'step:default/shipping', null];
    }

    #[DataProvider('keys')]
    public function testKeyGrammar(string $kind, string $key, ?string $type): void
    {
        self::assertSame($type, KeyGrammar::typeOf(Kind::from($kind), $key));
    }

    public function testRejectsUnknownKey(): void
    {
        $this->expectExceptionMessage('does not match the grammar');
        $this->validate(new Item(Kind::di(), 'nonsense', [], [new SourceLocation('a.xml', 1)], new ExtractorRef('di', 1)));
    }

    public function testRejectsWrongAttributeSet(): void
    {
        $this->expectExceptionMessage('attributes of type preference must be [type]');
        $this->validate($this->pref(['type' => 'X', 'extra' => 1]));
    }

    public function testRejectsUncappedString(): void
    {
        $this->expectExceptionMessage('longer than 200');
        $this->validate($this->pref(['type' => str_repeat('x', 201)]));
    }

    public function testRejectsUnsupportedValue(): void
    {
        $this->expectExceptionMessage('unsupported type');
        $this->validate($this->pref(['type' => new \DateTimeImmutable()]));
    }

    public function testRejectsEmptySource(): void
    {
        $this->expectExceptionMessage('source must not be empty');
        $this->validate(new Item(Kind::di(), 'preference:global/A', ['type' => 'B'], [], new ExtractorRef('di', 1)));
    }

    /** @return iterable<string, array{string, int}> */
    public static function badLocations(): iterable
    {
        yield 'absolute' => ['/tmp/x.xml', 1];
        yield 'dotdot' => ['src/../x.xml', 1];
        yield 'dot slash' => ['./x.xml', 1];
        yield 'line zero' => ['x.xml', 0];
    }

    #[DataProvider('badLocations')]
    public function testRejectsBadLocation(string $path, int $line): void
    {
        $this->expectException(InvalidItem::class);
        $this->validate(new Item(Kind::di(), 'preference:global/A', ['type' => 'B'], [new SourceLocation($path, $line)], new ExtractorRef('di', 1)));
    }

    public function testRejectsPathOutsideTree(): void
    {
        $this->expectExceptionMessage('not a file of the tree');
        (new ItemValidator())->validate($this->pref(['type' => 'B']), ['other.xml' => true]);
    }

    public function testRejectsDuplicates(): void
    {
        $this->expectExceptionMessage('duplicate');
        (new ItemValidator())->assertUnique([$this->pref(['type' => 'B']), $this->pref(['type' => 'C'])]);
    }

    public function testSourcesSortedDedupedAndCapped(): void
    {
        $sources = [];
        for ($i = 60; $i >= 1; $i--) {
            $sources[] = new SourceLocation('a.xml', $i);
        }
        $sources[] = new SourceLocation('a.xml', 3);
        $item = new Item(Kind::di(), 'preference:global/A', ['type' => 'B'], $sources, new ExtractorRef('di', 1));
        self::assertCount(50, $item->sources);
        self::assertSame(60, $item->sourceTruncated);
        self::assertSame(1, $item->sources[0]->line);
    }

    /** @param array<string, mixed> $attrs */
    private function pref(array $attrs): Item
    {
        return new Item(Kind::di(), 'preference:global/A', $attrs, [new SourceLocation('di.xml', 1)], new ExtractorRef('di', 1));
    }

    private function validate(Item $item): void
    {
        (new ItemValidator())->validate($item);
    }
}
