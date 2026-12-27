<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\JsEvents\JsEventsExtractor;
use CodeSurface\Extractor\Layout\LayoutExtractor;
use CodeSurface\Pack\Magewire\MagewireExtractor;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

final class JsEventsExtractorTest extends GoldenTestCase
{
    public function testMechanisms(): void
    {
        $result = $this->assertGolden(new JsEventsExtractor(), 'js-events/mechanisms', [new MagewireExtractor(), new LayoutExtractor(), new PhpApiExtractor()]);
        $items = self::byKey($result, 'js-events');
        $a = static fn (string $k): array => $items[$k]->attributes;

        self::assertSame(['mechanisms' => ['dispatchEvent'], 'targets' => ['window']], $a('dispatch:orchard:tree-planted'));
        self::assertSame(['mechanisms' => ['dispatchEvent'], 'targets' => ['document']], $a('dispatch:acme:ready'));
        self::assertSame(['element'], $a('dispatch:acme:element')['targets']);
        self::assertSame(['custom-event'], $a('dispatch:acme:step:*')['mechanisms']);
        self::assertSame(['dispatchEvent'], $a('dispatch:acme:*:done')['mechanisms']);
        self::assertSame(['alpine-dispatch'], $a('dispatch:acme:clicked')['mechanisms']);
        self::assertSame(['mechanisms' => ['alpine-on'], 'targets' => ['window']], $a('listen:acme-saved'));
        self::assertSame(['document'], $a('listen:acme-*-done')['targets']);
        self::assertSame(['mechanisms' => ['addEventListener'], 'targets' => ['window']], $a('listen:bakery:oven-open'));
        self::assertSame(['document'], $a('listen:acme:ready')['targets']);
        self::assertArrayNotHasKey('listen:click', $items);
        self::assertArrayNotHasKey('listen:keydown', $items);
        self::assertArrayNotHasKey('listen:submit', $items);
        self::assertArrayNotHasKey('listen:media', $items);
        self::assertSame(['mechanisms' => ['magewire'], 'targets' => ['window']], $a('dispatch:acme:saved-from-server'));
        self::assertSame(['magewire'], $a('dispatch:acme:legacy-browser')['mechanisms']);
        self::assertSame(1, $result->diagnostics['js-events']->get('dynamic_name'));

        foreach (['api:hyvaCheckout.arena', 'api:hyvaCheckout.arena.call', 'api:hyvaCheckout.orchard', 'api:hyvaCheckout.orchard.count',
            'api:hyvaCheckout.orchard.plantTree', 'api:hyvaCheckout.orchard.collect', 'api:hyvaCheckout.quoted'] as $k) {
            self::assertContains('defined', $a($k)['roles'], $k);
        }
        self::assertSame(['defined'], $a('api:hyvaCheckout.library.openDoor')['roles']);
        self::assertSame(['used'], $a('api:hyvaCheckout.garden.isOpen')['roles']);
        self::assertSame(['used'], $a('api:hyvaCheckout.engine.start')['roles']);
        self::assertSame(['defined', 'used'], $a('api:hyvaCheckout.orchard.collect')['roles']);
        self::assertArrayNotHasKey('api:hyvaCheckout.arena.call.callback', $items);
        self::assertArrayNotHasKey('api:hyvaCheckout.orchard.plantTree.seed', $items);
        self::assertSame(13, $items['dispatch:orchard:tree-planted']->sources[0]->line);

        // Magewire root followed through window.Magewire = window.Livewire and window.Livewire = Livewire2
        foreach (['directive', 'dispatchTo', 'find', 'hook', 'on', 'navigate'] as $m) {
            self::assertContains('defined', $a("api:Magewire.$m")['roles'], $m);
        }
        self::assertSame('src/view/frontend/web/js/bundle.js', $items['api:Magewire.dispatchTo']->sources[0]->path);
        self::assertContains('used', $a('api:Magewire.on')['roles']);
        self::assertArrayNotHasKey('api:Magewire.navigate.module_default', $items);

        // Hyvä Theme root `hyva` (js-events 3)
        self::assertSame(['defined', 'used'], $a('api:hyva.getThing')['roles']);
        self::assertSame(['defined'], $a('api:hyva.formatThing')['roles']);
        self::assertArrayNotHasKey('api:hyva.notRoot', $items);

        // @deprecated of an API path (js-events 4), from PHP and script comments
        $deprecated = static fn (string $path): ?string => $a("api:hyvaCheckout.museum$path")['deprecated'];
        self::assertSame('Use "enter()" instead.', $deprecated('.visit'));
        self::assertSame('The rooms have no lamps any more. See hyvaCheckout.museum.enter', $deprecated('.lamps'));
        self::assertSame($deprecated('.lamps'), $deprecated('.lamps.on'), 'a member goes with its object');
        self::assertSame('always false', $deprecated('.closed'));
        foreach (['', '.enter', '.openRoom', '.guests'] as $path) {
            self::assertNull($deprecated($path), $path);
        }
    }
}
