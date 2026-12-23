<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Check\CheckService;
use CodeSurface\Core\CoreMirrorSource;
use CodeSurface\Core\CoreVersions;
use CodeSurface\Core\InstalledCore;
use CodeSurface\Core\MirrorClient;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** On an Adobe Commerce shop, core checks cover open-source packages; Commerce packages are named, not built. */
final class CommerceCheckTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-commerce-' . bin2hex(random_bytes(4));
        foreach (['app/app/etc', 'app/vendor/composer', 'app/local-packages/acme-pay/src/Model', 'tmp', 'data', 'toolset'] as $d) {
            mkdir("{$this->base}/$d", 0777, true);
        }
        touch("{$this->base}/app/app/etc/env.php");
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/product-enterprise-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-staging', 'version' => '101.2.9', 'install-path' => '../magento/module-staging'],
        ]]));
        $ext = "{$this->base}/app/local-packages/acme-pay";
        file_put_contents("$ext/composer.json", '{"name": "acme/pay", "require": {"magento/module-quote": "*"}, "autoload": {"psr-4": {"Acme\\\\Pay\\\\": "src/"}}}');
        file_put_contents("$ext/src/Model/Pay.php", "<?php\nnamespace Acme\\Pay\\Model;\nclass Pay\n{\n    public function run(\\Magento\\Quote\\Model\\Quote \$quote, \\Magento\\Staging\\Model\\VersionManager \$versions): void\n    {\n        \$quote->getPayment();\n        \$versions->getCurrentVersion();\n    }\n}\n");
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private static function zip(array $files): string
    {
        $f = tempnam(sys_get_temp_dir(), 'msz');
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::OVERWRITE);
        foreach ($files as $path => $content) {
            $z->addFromString($path, $content);
            $z->setMtimeName($path, 946684800); // fixed time: deterministic zip bytes
        }
        $z->close();
        $bytes = (string) file_get_contents($f);
        unlink($f);
        return $bytes;
    }

    public function testCommercePackagesAreSkippedAndNamed(): void
    {
        $quote = static fn (string $v, string $sig): string => self::zip([
            'composer.json' => '{"name": "magento/module-quote", "version": "' . $v . '", "type": "magento2-module"}',
            'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment($sig): object\n    {\n    }\n}\n",
        ]);
        $z = ['q8' => $quote('101.2.8', ''), 'q9' => $quote('101.2.9', 'bool $strict')];
        $served = [
            'https://m.test/p2/magento/product-community-edition.json' => json_encode(['packages' => ['magento/product-community-edition' => [
                ['version' => '2.4.8', 'require' => ['magento/module-quote' => '101.2.8']],
                ['version' => '2.4.9', 'require' => ['magento/module-quote' => '101.2.9']],
            ]]]),
            'https://m.test/p2/magento/module-quote.json' => json_encode(['packages' => ['magento/module-quote' => [
                ['version' => '101.2.8', 'dist' => ['url' => 'https://m.test/q8.zip', 'shasum' => sha1($z['q8'])]],
                ['version' => '101.2.9', 'dist' => ['url' => 'https://m.test/q9.zip', 'shasum' => sha1($z['q9'])]],
            ]]]),
            'https://m.test/q8.zip' => $z['q8'],
            'https://m.test/q9.zip' => $z['q9'],
        ];
        $requested = [];
        $core = new CoreMirrorSource(
            new CoreVersions(new MirrorClient('https://m.test', null, 5, static function (string $url, ?string $to) use ($served, &$requested): array {
                $requested[] = $url;
                if (!isset($served[$url])) {
                    return [404, ''];
                }
                if ($to !== null) {
                    file_put_contents($to, $served[$url]);
                    return [200, ''];
                }
                return [200, $served[$url]];
            })),
            new InstalledCore("{$this->base}/app"), "{$this->base}/tmp", "{$this->base}/app", PackageConfig::load(),
        );
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git"], '/', "{$this->base}/toolset");
        $service = new CheckService($rc, "{$this->base}/app", "{$this->base}/data/store", "{$this->base}/data/checks", null, $core);
        $results = $service->run("{$this->base}/app/local-packages/acme-pay", null, null, null, true, null, null, true);
        self::assertTrue($service->coreStatus['ran']);
        self::assertSame(['magento/module-staging'], $service->coreStatus['commerce_skipped']);
        self::assertSame(['magento/module-quote'], array_map(static fn ($r) => $r['range']->package, $results), 'the open-source package is checked');
        self::assertArrayNotHasKey('magento/module-staging', $service->coreSkipped, 'not an error: a Commerce package');
        self::assertSame([], array_filter($requested, static fn (string $u): bool => str_contains($u, 'staging')), 'never looked up');

        $answer = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data/store", "{$this->base}/data/checks", $rc, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $core))
            ->call('check_extension', ['path' => 'local-packages/acme-pay']);
        self::assertSame(['magento/module-staging'], $answer['core']['commerce_skipped']);
        self::assertStringContainsString('Adobe Commerce: core checks cover open-source packages only', $answer['core']['commerce_note']);
    }
}
