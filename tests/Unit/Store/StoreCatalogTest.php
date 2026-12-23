<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Store;

use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** The instance store first, then the shared core store (core packages, same generation only). */
final class StoreCatalogTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-catalog-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function put(string $path): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, '{}');
    }

    public function testLayers(): void
    {
        $local = "{$this->base}/local";
        $shared = "{$this->base}/shared";
        $this->put("$shared/b8/magento/module-quote/2.4.8-p5/surface.json");
        $this->put("$shared/b8/magento/module-quote/2.4.9/surface.json");
        $this->put("$shared/b8/magento/module-quote/diffs/2.4.8-p5..2.4.9/diff.json");
        $this->put("$shared/b8/hyva-themes/magento2-hyva-checkout/1.3.17/surface.json"); // not core: never read from there
        $this->put("$shared/b7/magento/module-sales/2.4.9/surface.json");               // another generation
        $this->put("$local/b8/magento/module-quote/2.4.9/surface.json");
        $this->put("$local/b8/hyva-themes/magento2-hyva-checkout/3.0.3/surface.json");

        $c = new StoreCatalog(new StoreLayout($local), 8, $shared);
        self::assertSame("$local/b8/magento/module-quote/2.4.9/surface.json", $c->snapshotPath('magento/module-quote', '2.4.9'), 'the instance store first');
        self::assertSame("$shared/b8/magento/module-quote/2.4.8-p5/surface.json", $c->snapshotPath('magento/module-quote', '2.4.8-p5'), 'then the shared store');
        self::assertTrue($c->isShared('magento/module-quote', '2.4.8-p5'));
        self::assertFalse($c->isShared('magento/module-quote', '2.4.9'));
        self::assertSame("$local/b8/magento/module-quote/2.4.7-p10/surface.json", $c->snapshotPath('magento/module-quote', '2.4.7-p10'), 'missing in both: where a build writes');
        self::assertSame(['2.4.8-p5', '2.4.9'], $c->versions('magento/module-quote'));
        self::assertSame("$shared/b8/magento/module-quote/diffs/2.4.8-p5..2.4.9", $c->diffDir('magento/module-quote', '2.4.8-p5', '2.4.9'));
        self::assertSame("$local/b8/magento/module-quote/diffs/2.4.8..2.4.9", $c->diffDir('magento/module-quote', '2.4.8', '2.4.9'));
        self::assertFalse($c->has('hyva-themes/magento2-hyva-checkout', '1.3.17'), 'only Magento core is shared');
        self::assertFalse($c->has('magento/module-sales', '2.4.9'), 'a shared store of another generation is ignored');
        self::assertSame(['hyva-themes/magento2-hyva-checkout', 'magento/module-quote'], $c->packages());
        self::assertSame(['2.4.9'], (new StoreCatalog(new StoreLayout($local), 8))->versions('magento/module-quote'), 'without a shared store: as before');
    }
}
