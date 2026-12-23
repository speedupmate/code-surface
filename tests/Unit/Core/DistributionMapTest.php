<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Core;

use CodeSurface\Core\DistributionMap;
use CodeSurface\Pack\MageOs\MageOs;
use PHPUnit\Framework\TestCase;

/** Mage-OS ↔ Magento package map and base release from a Mage-OS lock. */
final class DistributionMapTest extends TestCase
{
    public function testReplaceDataAndBaseRelease(): void
    {
        $m = (new MageOs())->map('mageos-4.2.0', ['packages' => [
            ['name' => 'mage-os/product-community-edition', 'version' => '4.2.0', 'extra' => ['magento_version' => '2.4.9'], 'replace' => ['magento/product-community-edition' => '2.4.9']],
            ['name' => 'mage-os/module-quote', 'version' => '4.2.0', 'replace' => ['magento/module-quote' => '101.2.9']],
            ['name' => 'mage-os/framework', 'version' => '4.2.0', 'replace' => ['magento/framework' => '103.0.9']],
            ['name' => 'mage-os/module-ai-base', 'version' => '4.2.0'],
            ['name' => 'laminas/laminas-code', 'version' => '4.16.0'],
        ]]);
        self::assertSame('2.4.9', $m->baseRelease);
        self::assertSame('extra.magento_version of mage-os/product-community-edition', $m->baseFrom);
        self::assertSame("matches the product's replace of magento/product-community-edition (2.4.9)", $m->baseCheck);
        self::assertSame(['magento/framework' => 'mage-os/framework', 'magento/module-quote' => 'mage-os/module-quote', 'magento/product-community-edition' => 'mage-os/product-community-edition'], $m->map);
        self::assertSame(['mage-os/module-ai-base'], $m->additions, 'Mage-OS only; non-mage-os packages are not listed');
        self::assertFalse($m->nameRule);
        self::assertSame('mage-os/module-quote', $m->provider('magento/module-quote'));
        self::assertSame("mageos-4.2.0 is based on Magento 2.4.9 (from extra.magento_version of mage-os/product-community-edition; matches the product's replace of magento/product-community-edition (2.4.9))", $m->describe());
    }

    public function testNameRuleWithoutReplaceData(): void
    {
        $m = (new MageOs())->map('mageos-1.0.2', ['packages' => [
            ['name' => 'mage-os/product-community-edition', 'version' => '1.0.2', 'extra' => ['magento_version' => '2.4.7-p1']],
            ['name' => 'mage-os/module-quote', 'version' => '1.0.2'],
        ]]);
        self::assertTrue($m->nameRule);
        self::assertSame('2.4.7-p1', $m->baseRelease);
        self::assertNull($m->baseCheck, 'no replace of the Magento product to check against');
        self::assertSame(['magento/module-quote' => 'mage-os/module-quote', 'magento/product-community-edition' => 'mage-os/product-community-edition'], $m->map);
        self::assertSame([], $m->additions);
        self::assertStringContainsString('its lock has no replace data, so mage-os/X is taken as magento/X', $m->describe());
    }

    public function testBaseMismatchIsReported(): void
    {
        $m = (new MageOs())->map('mageos-9.0.0', ['packages' => [
            ['name' => 'mage-os/product-community-edition', 'version' => '9.0.0', 'extra' => ['magento_version' => '2.4.9'], 'replace' => ['magento/product-community-edition' => '2.4.10']],
        ]]);
        self::assertSame("differs from the product's replace of magento/product-community-edition (2.4.10)", $m->baseCheck);
    }
}
