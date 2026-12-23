<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\Config\ConfigExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

final class ConfigExtractorTest extends GoldenTestCase
{
    public function testSystemAndDefaults(): void
    {
        $result = $this->assertGolden(new ConfigExtractor(), 'config/system');
        $items = self::byKey($result, 'config');
        $d = $result->diagnostics['config'];
        self::assertSame(1, $d->get('include_external'));

        self::assertSame(['tab' => 'acme', 'resource' => 'Acme_Config::config', 'show_in' => ['default', 'website']], $items['section:acme_checkout']->attributes, 'later file in byte order (src/ after second/) wins');
        self::assertSame(['second/etc/adminhtml/system.xml', 'src/etc/adminhtml/system.xml'], array_map(static fn ($l) => $l->path, $items['section:acme_checkout']->sources));
        self::assertSame(2, $d->get('merge_conflict'));
        self::assertArrayHasKey('field:acme_checkout/extra/flag', $items);
        $enabled = $items['field:acme_checkout/general/enabled']->attributes;
        self::assertSame('Magento\\Config\\Model\\Config\\Source\\Yesno', $enabled['source_model']);
        self::assertTrue($enabled['can_restore']);
        $mode = $items['field:acme_checkout/general/mode']->attributes;
        self::assertSame('acme/legacy/mode', $mode['config_path']);
        self::assertSame(['enabled' => '1'], $mode['depends']->values);
        self::assertSame('Acme\\Config\\Block\\Advanced', $items['group:acme_checkout/general/advanced']->attributes['frontend_model']);
        self::assertArrayHasKey('field:acme_checkout/general/advanced/limit', $items);
        self::assertSame('src/etc/adminhtml/system/component/payment.xml', $items['field:acme_checkout/payment/title']->sources[0]->path);
        self::assertSame('src/etc/adminhtml/system/component/payment/nested.xml', $items['field:acme_checkout/payment/sort']->sources[0]->path);
        self::assertSame(['default', 'store'], $items['group:acme_checkout/payment']->attributes['show_in']);

        self::assertSame('1', $items['default:default/acme_checkout/general/enabled']->attributes['value']);
        self::assertNull($items['default:default/acme_checkout/general/empty']->attributes['value']);
        self::assertSame('<p>Some markup</p>', $items['default:default/acme_checkout/general/html']->attributes['value']);
        self::assertStringStartsWith('…sha256:', $items['default:default/acme_checkout/general/long']->attributes['value']);
        self::assertSame('0', $items['default:websites/base/acme_checkout/general/enabled']->attributes['value']);
        self::assertSame('slow', $items['default:stores/default/acme_checkout/general/mode']->attributes['value']);

        $golden = (string) file_get_contents(self::FIXTURES . '/config/system/expected.json');
        foreach (['Checkout label text', 'Long help text', 'Acme tab label'] as $text) {
            self::assertStringNotContainsString($text, $golden);
        }
    }
}
