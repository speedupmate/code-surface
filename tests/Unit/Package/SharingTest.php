<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Package;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Package\Sharing;
use CodeSurface\Tests\Support\ExamplePack;
use PHPUnit\Framework\TestCase;

/** Sharing classes from config and from release locks. */
final class SharingTest extends TestCase
{
    use ExamplePack;

    public function testClasses(): void
    {
        $config = PackageConfig::load();
        self::assertSame(Sharing::PRIVATE, Sharing::of('acme/checkout', $config));
        foreach (['hyva-themes/magento2-theme-module', 'hyva-themes/magento2-default-theme', 'hyva-themes/magento2-compat-module-fallback', 'hyva-themes/magento2-base-layout-reset',
            'hyva-themes/magento2-email-module', 'hyva-themes/magento2-order-cancellation-webapi', 'hyva-themes/magento2-mollie-theme-bundle', 'magewirephp/magewire'] as $p) {
            self::assertSame(Sharing::PUBLIC, Sharing::of($p, $config), $p);
        }
        self::assertSame(Sharing::PUBLIC, Sharing::of('magento/module-quote', $config, ['license' => ['OSL-3.0', 'AFL-3.0']]));
        self::assertSame(Sharing::PUBLIC, Sharing::of('magento/zend-pdf', $config, ['license' => ['BSD-3-Clause']]));
        self::assertSame(Sharing::LOCAL_ONLY, Sharing::of('magento/module-page-builder', $config, ['license' => ['proprietary']]));
        self::assertSame(Sharing::LOCAL_ONLY, Sharing::of('magento/security-package', $config, ['type' => 'metapackage']), 'no licence field');
        self::assertSame(Sharing::LOCAL_ONLY, Sharing::of('magento/module-staging', $config), 'not in the lock (Adobe Commerce) or unknown');
        self::assertSame(Sharing::LOCAL_ONLY, Sharing::of('acme/x', $config, ['license' => ['GPL-3.0-only']]), 'not on the open list');
        self::assertSame('', Sharing::repoSuffix(Sharing::PUBLIC));
        self::assertSame('-private', Sharing::repoSuffix(Sharing::PRIVATE));
        self::assertNull(Sharing::repoSuffix(Sharing::LOCAL_ONLY));
    }

    public function testGuard(): void
    {
        Sharing::assertAllowed('magewirephp/magewire', Sharing::PUBLIC, Sharing::PUBLIC);
        $this->expectExceptionMessage('magento/module-page-builder is local-only: it may not go into a public repo (proprietary, unlicensed or Commerce packages stay local)');
        Sharing::assertAllowed('magento/module-page-builder', Sharing::LOCAL_ONLY, Sharing::PUBLIC);
    }
}
