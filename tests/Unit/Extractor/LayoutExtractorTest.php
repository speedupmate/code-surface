<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\Layout\LayoutExtractor;
use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Tests\Support\GoldenTestCase;

final class LayoutExtractorTest extends GoldenTestCase
{
    public function testElements(): void
    {
        $result = $this->assertGolden(new LayoutExtractor(), 'layout/elements');
        $items = self::byKey($result, 'layout');
        self::assertSame(1, $result->diagnostics['layout']->get('xml_error'));

        $handle = $items['handle:frontend/acme_index_index']->attributes;
        self::assertSame(['acme_base', 'acme_magewire'], $handle['updates']);
        self::assertSame('2columns-left', $handle['page_layout']);
        self::assertSame(['1column'], $items['page-layout:frontend/acme-wide']->attributes['updates']);

        $form = $items['element:frontend/acme_index_index/block:acme.form']->attributes;
        self::assertSame('Acme\\Layout\\Block\\Form', $form['class']);
        self::assertSame('container:acme.wrapper', $form['parent']);
        self::assertFalse($form['cacheable']);
        self::assertSame(['setTitle'], $form['actions']);
        $args = CanonicalJson::encodeCompact($form['arguments']);
        self::assertStringContainsString('"magewire":{"type":"object","value":"Acme\\\\Layout\\\\Magewire\\\\Form"}', $args);
        self::assertStringContainsString('"link":{"type":"url","value":"acme/form/save"}', $args);
        self::assertStringContainsString('"groups":{"type":"array","value":{"first":{"type":"array","value":{"class":{"type":"string","value":"a"}}}', $args);

        $anon = $items['element:frontend/acme_index_index/block:@anon(Acme_Layout::form/child.phtml)']->attributes;
        self::assertSame('block:acme.form', $anon['parent']);
        self::assertTrue($items['element:frontend/acme_index_index/referenceBlock:acme.removed']->attributes['remove']);
        self::assertFalse($items['element:frontend/acme_index_index/referenceBlock:acme.form']->attributes['display']);
        self::assertSame(['unsetChild'], $items['element:frontend/acme_index_index/referenceBlock:acme.form~2']->attributes['actions']);
        self::assertSame('sidebar', $items['element:frontend/acme_index_index/move:acme.form']->attributes['destination']);
        self::assertArrayHasKey('element:frontend/acme_index_index/remove:acme.legacy', $items);
        self::assertTrue($items['element:frontend/acme_index_index/container:acme.wrapper']->attributes['label_present']);
        self::assertFalse($items['element:adminhtml/acme_index_index/referenceContainer:content']->attributes['remove']);

        $golden = (string) file_get_contents(self::FIXTURES . '/layout/elements/expected.json');
        self::assertStringNotContainsString('Wrapper label text', $golden);
        self::assertStringNotContainsString('hyva_checkout', $golden);
    }
}
