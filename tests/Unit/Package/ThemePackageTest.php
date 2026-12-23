<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Package;

use CodeSurface\Extractor\JsEvents\JsEventsExtractor;
use CodeSurface\Extractor\Layout\LayoutExtractor;
use CodeSurface\Pack\Magewire\MagewireExtractor;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Extractor\Templates\TemplatesExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

/** A theme read as virtual modules. */
final class ThemePackageTest extends GoldenTestCase
{
    private const PACKAGE = self::FIXTURES . '/theme/basic/package';

    public function testModulesFromThemeFolders(): void
    {
        $meta = self::tree(self::PACKAGE)->metadata;
        self::assertSame('magento2-theme', $meta->type);
        self::assertSame([
            ['name' => 'Hyva_Theme', 'path' => 'Hyva_Theme', 'view_prefix' => 'view/frontend/'],
            ['name' => 'Magento_Checkout', 'path' => 'Magento_Checkout', 'view_prefix' => 'view/frontend/'],
        ], $meta->modules);
        self::assertSame('view/frontend/templates/cart/form.phtml', $meta->pathInModule('Magento_Checkout/templates/cart/form.phtml'));
        self::assertNull($meta->pathInModule('web/js/theme.js'), 'theme-level files belong to no module');
    }

    public function testKeysEqualModuleKeys(): void
    {
        $deps = [new MagewireExtractor(), new LayoutExtractor(), new PhpApiExtractor(), new TemplatesExtractor()];
        $r = $this->runOn(self::PACKAGE, [new JsEventsExtractor(), ...$deps], 'js-events');
        $templates = array_keys(self::byKey($this->runOn(self::PACKAGE, $deps, 'templates'), 'templates'));
        sort($templates);
        self::assertSame(['template:frontend/Hyva_Theme::note.phtml', 'template:frontend/Magento_Checkout::cart/form.phtml'], $templates);
        $layout = self::byKey($r, 'layout');
        self::assertArrayHasKey('handle:frontend/checkout_cart_index', $layout);
        self::assertSame('Magento_Checkout/layout/checkout_cart_index.xml', $layout['handle:frontend/checkout_cart_index']->sources[0]->path);
        $js = self::byKey($r, 'js-events');
        self::assertArrayHasKey('dispatch:acme:cart-rendered', $js);
        self::assertArrayHasKey('api:hyva.formatThing', $js);
        self::assertArrayNotHasKey('dispatch:acme:root-level', $js);
    }
}
