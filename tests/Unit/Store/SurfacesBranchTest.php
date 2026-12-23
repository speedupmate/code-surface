<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Store;

use CodeSurface\Package\Sharing;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Store\SurfacesBranch;
use CodeSurface\Store\WantedBranches;
use PHPUnit\Framework\TestCase;

final class SurfacesBranchTest extends TestCase
{
    public function testNames(): void
    {
        self::assertSame('surface/magento-2.4.9', SurfacesBranch::name('magento-2.4.9'));
        self::assertSame('surface/mage-os-4.2.0', SurfacesBranch::name('mageos-4.2.0'));
        self::assertSame('surface/acme-checkout-1.0.2', SurfacesBranch::name('acme-checkout-1.0.2'));
    }

    public function testReposPerClass(): void
    {
        self::assertSame(['magento-surfaces', 'hyva-surfaces-private', null], array_map(Sharing::surfacesRepo(...), [Sharing::PUBLIC, Sharing::PRIVATE, Sharing::LOCAL_ONLY]));
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_SHARED_REPOS' => '/srv', 'CODE_SURFACE_DATA' => '/data'], '/', '/toolsets/code-surface/1');
        self::assertSame('/srv/magento-surfaces/hyva-surfaces-private.git', WantedBranches::hostPath('hyva-surfaces-private', $rc));
        self::assertSame('/srv/magento-sources/magento-sources-private.git', WantedBranches::hostPath('magento-sources-private', $rc));
        self::assertSame('/data/shared/magento-surfaces/hyva-surfaces-private.git', WantedBranches::copyOf('hyva-surfaces-private', $rc));
    }
}
