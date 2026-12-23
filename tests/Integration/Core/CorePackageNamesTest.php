<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Core\CorePackages;
use CodeSurface\Core\CoreRepoSource;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/**
 * Against the magento-sources repo (skipped without it): every magento/* PSR-4 namespace of the 2.4.9 lock
 * maps to its own package, and a class of each separate framework package resolves to a package that builds.
 */
final class CorePackageNamesTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        if (!is_dir(self::repo())) {
            self::markTestSkipped('magento-sources repo not in this instance');
        }
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-names-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/tmp', 0777, true);
    }

    protected function tearDown(): void
    {
        if (isset($this->base)) {
            Paths::removeDir($this->base);
        }
    }

    public function testEveryNamespaceOfTheLockMapsToItsPackage(): void
    {
        $repo = new CoreRepoSource(self::repo(), null, $this->base . '/tmp', null, PackageConfig::load());
        if (!$repo->has('2.4.9')) {
            self::markTestSkipped('2.4.9 not in the magento-sources repo');
        }
        $git = new \Symfony\Component\Process\Process(['git', '-c', 'safe.directory=' . self::repo(), '-C', self::repo(), 'show', 'refs/heads/magento-2.4.9:composer.lock']);
        $lock = json_decode($git->mustRun()->getOutput(), true);
        self::assertIsArray($lock);
        $wrong = [];
        foreach ($lock['packages'] as $p) {
            foreach (str_starts_with($p['name'], 'magento/') ? array_keys((array) ($p['autoload']['psr-4'] ?? [])) : [] as $ns) {
                $ns = rtrim($ns, '\\');
                if (!str_starts_with($ns, 'Magento\\')) {
                    continue;
                }
                $mapped = CorePackages::forClass($ns . '\\Some\\Thing');
                if ($mapped !== $p['name'] && !($p['name'] === CorePackages::FRAMEWORK && CorePackages::isPart((string) $mapped))) {
                    $wrong[] = "$ns -> $mapped ({$p['name']})";
                }
            }
        }
        self::assertSame([], $wrong);

        $pipeline = new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource(null, $this->base . '/tmp'), new StoreLayout($this->base . '/store'), PackageConfig::load());
        foreach (['magento/framework-amqp', 'magento/framework-bulk', 'magento/framework-message-queue', 'magento/framework-stomp'] as $package) {
            $built = $pipeline->build($package, '2.4.9', $repo, $this->base . '/out/' . basename($package));
            $classes = array_values(array_filter(array_column(json_decode((string) file_get_contents($built->paths['json']), true)['items'], 'key'), static fn (string $k): bool => str_starts_with($k, 'class:')));
            self::assertNotEmpty($classes, $package);
            self::assertSame($package, CorePackages::forClass(substr($classes[0], 6)), "a class of $package resolves to it");
        }
    }

    /** module-payment-services-paypal 2.4.9 builds; getConfigItem() keeps every member of its long native union. */
    public function testLongNativeTypeBuilds(): void
    {
        $repo = new CoreRepoSource(self::repo(), null, $this->base . '/tmp', null, PackageConfig::load());
        if (!$repo->has('2.4.9')) {
            self::markTestSkipped('2.4.9 not in the magento-sources repo');
        }
        $pipeline = new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource(null, $this->base . '/tmp'), new StoreLayout($this->base . '/store'), PackageConfig::load());
        $built = $pipeline->build('magento/module-payment-services-paypal', '2.4.9', $repo, $this->base . '/out');
        $items = json_decode((string) file_get_contents($built->paths['json']), true)['items'];
        $method = array_values(array_filter($items, static fn (array $i): bool => $i['key'] === 'method:Magento\\PaymentServicesPaypal\\Api\\PaymentConfigManagementInterface::getConfigItem'))[0];
        self::assertIsArray($method['attributes']['return_type']);
        self::assertGreaterThan(3, count($method['attributes']['return_type']));
        foreach ($method['attributes']['return_type'] as $t) {
            self::assertLessThanOrEqual(200, strlen($t));
        }
    }

    /** Against the real 2.4.9 lock: exactly the proprietary packages (10 magento/* and Braintree) are local-only. */
    public function testSharingOfTheReleaseLock(): void
    {
        $git = new \Symfony\Component\Process\Process(['git', '-c', 'safe.directory=' . self::repo(), '-C', self::repo(), 'show', 'refs/heads/magento-2.4.9:composer.lock']);
        $lock = json_decode($git->mustRun()->getOutput(), true);
        $local = [];
        foreach ($lock['packages'] as $p) {
            if (\CodeSurface\Package\Sharing::of($p['name'], PackageConfig::load(), $p) === \CodeSurface\Package\Sharing::LOCAL_ONLY && ($p['type'] ?? '') !== 'metapackage'
                && in_array('proprietary', (array) ($p['license'] ?? []), true)) {
                $local[] = $p['name'];
            }
        }
        sort($local);
        self::assertSame(['magento/module-async-config', 'magento/module-aws-s3', 'magento/module-aws-s3-page-builder', 'magento/module-catalog-page-builder-analytics',
            'magento/module-cms-page-builder-analytics', 'magento/module-inventory-requisition-list', 'magento/module-page-builder', 'magento/module-page-builder-admin-analytics',
            'magento/module-page-builder-analytics', 'magento/module-page-builder-image-attribute', 'paypal/module-braintree-core'], $local);
    }

    /** Against the real Mage-OS locks: 4.2.0 (replace data, 18 additions, base 2.4.9) and 1.0.2 (no replace data). */
    public function testMageOsMapsOfTheRealLocks(): void
    {
        $repo = new CoreRepoSource(self::repo(), null, sys_get_temp_dir(), null, PackageConfig::load());
        if (!$repo->has('mageos-4.2.0') || !$repo->has('mageos-1.0.2')) {
            self::markTestSkipped('no Mage-OS branches in the magento-sources repo');
        }
        $m = $repo->distributionMap('mageos-4.2.0');
        self::assertNotNull($m);
        self::assertSame(['2.4.9', false], [$m->baseRelease, $m->nameRule]);
        self::assertStringStartsWith('matches', (string) $m->baseCheck);
        self::assertCount(350, $m->map);
        self::assertSame([], array_filter($m->map, static fn (string $os, string $mg): bool => substr($os, 8) !== substr($mg, 8), ARRAY_FILTER_USE_BOTH), 'mage-os/X replaces magento/X');
        self::assertCount(18, $m->additions);
        self::assertContains('mage-os/module-ai-base', $m->additions);
        self::assertSame('mage-os/module-quote', $repo->lockEntry('mageos-4.2.0', 'magento/module-quote')['name']);

        $old = $repo->distributionMap('mageos-1.0.2');
        self::assertNotNull($old);
        self::assertSame(['2.4.7-p1', true], [$old->baseRelease, $old->nameRule]);
        self::assertSame('mage-os/module-quote', $repo->lockEntry('mageos-1.0.2', 'magento/module-quote')['name'], 'served through the name rule');
        self::assertNull($repo->distributionMap('2.4.9'));
    }

    private static function repo(): string
    {
        return RuntimeConfig::resolve()->coreRepo;
    }
}
