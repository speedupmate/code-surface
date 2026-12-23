<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\Layout\LayoutExtractor;
use CodeSurface\Pack\Magewire\MagewireExtractor;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class MagewireExtractorTest extends GoldenTestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function majors(): iterable
    {
        yield 'magewire 1' => ['v1', 1];
        yield 'magewire 3' => ['v3', 3];
    }

    #[DataProvider('majors')]
    public function testComponents(string $case, int $major): void
    {
        $result = $this->assertGolden(new MagewireExtractor(), "magewire/$case", [new LayoutExtractor(), new PhpApiExtractor()]);
        $items = self::byKey($result, 'magewire');
        $A = 'Acme\\Magewire\\Magewire\\Address';
        $B = 'Acme\\Magewire\\Magewire\\Base\\AbstractForm';

        $c = $items["component:$A"]->attributes;
        self::assertSame($major, $c['magewire_major']);
        self::assertSame(['frontend/acme_index_index/acme.address'], $c['layout_bindings']);
        self::assertSame(['Magewirephp\\Magewire\\Features\\SupportMagewireBackwardsCompatibility\\HandleBackwardsCompatibility(enabled: false)'], $c['php_attributes']);
        self::assertSame(['internalSave'], $c['uncallables']);
        self::assertSame(['data', 'save'], $c['loader']);
        self::assertSame(['mount', 'updatedCountryId'], $c['lifecycle_hooks']);
        self::assertTrue($items["component:$B"]->attributes['abstract']);
        self::assertArrayHasKey('component:Acme\\Magewire\\Model\\BoundOnly', $items);
        self::assertArrayNotHasKey('component:Acme\\Magewire\\Model\\NotAComponent', $items);
        self::assertSame(1, $result->diagnostics['magewire']->get('binding_external_class'));

        self::assertSame(['Magewirephp\\Magewire\\Attributes\\Locked'], $items["property:$A::\$countryId"]->attributes['php_attributes']);
        self::assertSame($B, $items["property:$A::\$data"]->attributes['declared_in']);
        self::assertArrayNotHasKey("property:$A::\$shared", $items);
        self::assertArrayNotHasKey("property:$A::\$secret", $items);
        self::assertArrayNotHasKey("property:$A::\$listeners", $items);

        foreach (['save', 'reset', 'refreshAddress', 'onCart', 'validateForm'] as $m) {
            self::assertArrayHasKey("method:$A::$m", $items, $m);
        }
        foreach (['mount', 'updatedCountryId', 'internalSave', 'helper', 'create', '__toString'] as $m) {
            self::assertArrayNotHasKey("method:$A::$m", $items, $m);
        }
        self::assertArrayNotHasKey("method:$B::validateForm", $items, 'abstract');

        self::assertSame(['handler' => 'clear', 'via' => 'property'], $items["listener:$A@form_reset"]->attributes);
        self::assertSame(['handler' => 'refresh', 'via' => 'property'], $items["listener:$A@refresh"]->attributes);
        self::assertSame(['handler' => 'onCart', 'via' => 'attribute'], $items["listener:$A@cart_updated"]->attributes);

        foreach (["out:$A@dispatchBrowserEvent:acme:country-changed", "out:$A@dispatch:acme-address-*", "out:$A@emitSelf:address_refreshed",
            "out:$A@emit:form_saved", "out:$B@emit:form_saved", "out:$B@emitTo:form_saved_to",
            "out:$A@dispatch:acme_rejected", "out:$A@dispatch:*_address_saved", "out:$A@emit:acme_*_done"] as $k) {
            self::assertArrayHasKey($k, $items, $k);
        }
        self::assertSame(1, $result->diagnostics['magewire']->get('dynamic_event'));
    }

    public function testMajorFromConstraint(): void
    {
        self::assertSame(1, MagewireExtractor::major('^1.13.3'));
        self::assertSame(3, MagewireExtractor::major('~3.7.2'));
        self::assertSame(1, MagewireExtractor::major('^1.13 || ^3.0'));
        self::assertNull(MagewireExtractor::major(null));
    }
}
