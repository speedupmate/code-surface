<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Version;

use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Version\Constraints;
use CodeSurface\Version\VersionOrder;
use PHPUnit\Framework\TestCase;

final class VersionTest extends TestCase
{
    public function testOrderAndLines(): void
    {
        $tags = ['3.0.3', '1.3.1000-beta2', '3.0.0', '1.3.16', '3.0.0-beta1', '1.4.0-beta6', '3.0.0.1', '1.3.15.1', '1.3.17', '1.4.0-beta1', '3.0.0-beta.1'];
        self::assertSame(['1.3.15.1', '1.3.16', '1.3.17', '1.3.1000-beta2', '1.4.0-beta1', '1.4.0-beta6', '3.0.0-beta.1', '3.0.0-beta1', '3.0.0', '3.0.0.1', '3.0.3'], VersionOrder::sort($tags));
        self::assertSame('3.0', VersionOrder::line('3.0.0.1'));
        self::assertSame('1.3', VersionOrder::line('1.3.15.1'));
        self::assertSame('1.4.0-beta', VersionOrder::line('1.4.0-beta6'));
        self::assertSame('1.3.1000-beta', VersionOrder::line('1.3.1000-beta2'));
        self::assertSame('3.0.0-beta', VersionOrder::line('3.0.0-beta.1'));
        self::assertTrue(VersionOrder::isStable('3.0.0.1'));
        self::assertFalse(VersionOrder::isStable('1.4.0-beta1'));
    }

    public function testConstraints(): void
    {
        self::assertSame(1, Constraints::lowestMajor('^1.13.3'));
        self::assertSame(3, Constraints::lowestMajor('~3.7.2'));
        self::assertNull(Constraints::lowestMajor('*'));
        self::assertTrue(Constraints::intersects('~3.7.2', '^3.0'));
        self::assertFalse(Constraints::intersects('~3.7.2', '~3.8.0'));
        $mw = ['1.13.4', '3.7.2', '3.8.0', '3.8.1'];
        self::assertSame('1.13.4', Constraints::newestSatisfying($mw, '^1.13.3'));
        self::assertSame('3.7.2', Constraints::newestSatisfying($mw, '~3.7.2'));
        self::assertSame('3.8.1', Constraints::newestSatisfying($mw, '~3.8.0'));
        $v1bc = ['1.0.0', '1.0.1', '1.0.2'];
        self::assertSame('1.0.1', Constraints::newestSatisfying(['1.0.0', '1.0.1'], '^1.0'));
        self::assertNull(Constraints::newestSatisfying($v1bc, '^2.0'));
    }

    public function testCatalog(): void
    {
        $root = sys_get_temp_dir() . '/code-surface-cat-' . bin2hex(random_bytes(4));
        try {
            foreach (['1.0.1', '1.0.0.1', '2.0.0', '1.0.0', '1.1.0-beta1'] as $v) {
                mkdir("$root/b2/acme/demo/$v", 0777, true);
                touch("$root/b2/acme/demo/$v/surface.json");
            }
            mkdir("$root/b2/acme/demo/diffs/1.0.0..1.0.1", 0777, true);
            mkdir("$root/b2/acme/empty/9.9.9", 0777, true);
            $c = new StoreCatalog(new StoreLayout($root), 2);
            self::assertSame(['1.0.0', '1.0.0.1', '1.0.1', '1.1.0-beta1', '2.0.0'], $c->versions('acme/demo'));
            self::assertSame(['acme/demo'], $c->packages());
            self::assertTrue($c->has('acme/demo', '2.0.0'));
            self::assertSame([], (new StoreCatalog(new StoreLayout($root), 1))->versions('acme/demo'));
        } finally {
            Paths::removeDir($root);
        }
    }
}
