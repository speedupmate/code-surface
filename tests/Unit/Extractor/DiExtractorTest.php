<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\Di\DiExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

final class DiExtractorTest extends GoldenTestCase
{
    public function testWiring(): void
    {
        $result = $this->assertGolden(new DiExtractor(), 'di/wiring');
        $items = self::byKey($result, 'di');
        $a = static fn (string $k): array => $items[$k]->attributes;

        self::assertSame(['type' => 'Acme\\Di\\Model\\BetterThing'], $a('preference:global/Acme\\Di\\Api\\ThingInterface'));
        self::assertCount(2, $items['preference:global/Acme\\Di\\Api\\ThingInterface']->sources);
        self::assertSame(1, $result->diagnostics['di']->get('duplicate'));
        self::assertSame(['shared' => false], $a('type:global/Acme\\Di\\Model\\Registry'));
        self::assertArrayNotHasKey('type:global/Magento\\Checkout\\Model\\Session', $items);
        self::assertSame(['type' => 'Acme\\Di\\Plugin\\Session', 'sort_order' => 10, 'disabled' => false], $a('plugin:global/Magento\\Checkout\\Model\\Session/acme_session'));
        self::assertSame(['type' => null, 'sort_order' => null, 'disabled' => true], $a('plugin:global/Magento\\Checkout\\Model\\Session/vendor_other'));
        self::assertSame('Acme\\Di\\Plugin\\FrontendSession', $a('plugin:frontend/Magento\\Checkout\\Model\\Session/acme_session')['type']);
        self::assertSame(['type' => 'Monolog\\Logger', 'shared' => false], $a('virtual-type:global/AcmeLogger'));
        self::assertSame(['xsi_type' => 'array', 'value' => null, 'shared' => null], $a('argument:global/AcmeLogger/handlers'));
        self::assertSame(['xsi_type' => 'object', 'value' => 'Acme\\Di\\Logger\\Handler', 'shared' => false], $a('argument:global/AcmeLogger/handlers/system'));
        self::assertArrayHasKey('argument:global/AcmeLogger/handlers/checkout%2Fcart', $items);
        self::assertSame(['xsi_type' => 'array', 'value' => null, 'shared' => null], $a('argument:global/AcmeLogger/empty'));
        self::assertSame('Acme\\Di\\Model\\Mode::FAST', $a('argument:global/Acme\\Di\\Model\\Thing/mode')['value']);
        self::assertSame('init_parameter', $a('argument:global/Acme\\Di\\Model\\Thing/env')['xsi_type']);
        self::assertNull($a('argument:global/Acme\\Di\\Model\\Thing/nothing')['value']);
        self::assertSame('Acme\\Di\\Model\\Source', $a('argument:global/Acme\\Di\\Model\\Thing/options')['value']);
    }
}
