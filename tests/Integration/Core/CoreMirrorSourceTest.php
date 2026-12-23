<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Core\CoreMirrorSource;
use CodeSurface\Core\CoreVerificationLog;
use CodeSurface\Core\CoreVersions;
use CodeSurface\Core\InstalledCore;
use CodeSurface\Core\MirrorClient;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** Against a fake mirror (no network): versions, checksums, framework parts, vendor verification. */
final class CoreMirrorSourceTest extends TestCase
{
    private string $base;
    /** @var array<string, string> url => body */
    private array $served = [];
    /** @var list<string> */
    private array $agents = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-core-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/tmp', 0777, true);
        mkdir($this->base . '/app/vendor/composer', 0777, true);
        $this->base = (string) realpath($this->base);
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    /** @param array<string, string> $files */
    private function zip(array $files): string
    {
        $f = $this->base . '/z-' . bin2hex(random_bytes(3)) . '.zip';
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::CREATE);
        foreach ($files as $path => $content) {
            $z->addFromString($path, $content);
            $z->setMtimeName($path, 946684800); // fixed time: deterministic zip bytes
        }
        $z->close();
        return (string) file_get_contents($f);
    }

    private function mirror(): MirrorClient
    {
        return new MirrorClient('https://mirror.test', $this->base . '/meta', 5, function (string $url, ?string $saveTo): array {
            $this->agents[] = MirrorClient::userAgent();
            if (!isset($this->served[$url])) {
                return [404, ''];
            }
            if ($saveTo !== null) {
                file_put_contents($saveTo, $this->served[$url]);
                return [200, ''];
            }
            return [200, $this->served[$url]];
        });
    }

    private function serve(): void
    {
        $quote = $this->zip([
            'composer.json' => '{"name": "magento/module-quote", "version": "101.2.9", "type": "magento2-module"}',
            'registration.php' => "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Magento_Quote', __DIR__);\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment(): object\n    {\n        return \$this;\n    }\n}\n",
            'Test/Unit/QuoteTest.php' => "<?php\nnamespace Magento\\Quote\\Test\\Unit;\nclass QuoteTest\n{\n}\n",
        ]);
        $saas = $this->zip([
            'composer.json' => '{"name": "magento/module-saas-common", "version": "103.4.25", "type": "magento2-module"}',
            'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_SaasCommon"/></config>',
            'Model/Exporter.php' => "<?php\nnamespace Magento\\SaasCommon\\Model;\nclass Exporter\n{\n    public function export(): void\n    {\n    }\n}\n",
        ]);
        $framework = $this->zip([
            'composer.json' => '{"name": "magento/framework", "version": "103.0.9"}',
            'DataObject.php' => "<?php\nnamespace Magento\\Framework;\nclass DataObject\n{\n}\n",
            'App/Http.php' => "<?php\nnamespace Magento\\Framework\\App;\nclass Http\n{\n}\n",
            'App/Test/Unit/HttpTest.php' => "<?php\nnamespace Magento\\Framework\\App\\Test\\Unit;\nclass HttpTest\n{\n}\n",
        ]);
        $this->served = [
            'https://mirror.test/p2/magento/product-community-edition.json' => json_encode(['minified' => 'composer/2.0', 'packages' => ['magento/product-community-edition' => [
                ['name' => 'magento/product-community-edition', 'version' => '2.4.9', 'require' => ['magento/module-quote' => '101.2.9', 'magento/framework' => '103.0.9', 'magento/security-package' => '1.1.8', 'magento/module-saas-common' => '103.4.25']],
                ['version' => '2.4.9-beta1'],
                ['version' => '2.4.8'],
            ]]]),
            'https://mirror.test/p2/magento/security-package.json' => json_encode(['packages' => ['magento/security-package' => [
                ['version' => '1.1.8', 'require' => ['magento/module-re-captcha-ui' => '1.1.6']],
            ]]]),
            'https://mirror.test/p2/magento/module-quote.json' => json_encode(['packages' => ['magento/module-quote' => [
                ['version' => '101.2.9', 'dist' => ['url' => 'https://mirror.test/q.zip', 'shasum' => sha1($quote)]],
            ]]]),
            'https://mirror.test/p2/magento/framework.json' => json_encode(['packages' => ['magento/framework' => [
                ['version' => '103.0.9', 'dist' => ['url' => 'https://mirror.test/f.zip', 'shasum' => sha1($framework)]],
            ]]]),
            'https://mirror.test/p2/magento/module-saas-common.json' => json_encode(['packages' => ['magento/module-saas-common' => [
                ['version' => '103.4.25', 'dist' => ['url' => 'https://mirror.test/s.zip', 'shasum' => sha1($saas)]],
            ]]]),
            'https://mirror.test/s.zip' => $saas,
            'https://mirror.test/q.zip' => $quote,
            'https://mirror.test/f.zip' => $framework,
        ];
    }

    private function source(?InstalledCore $installed = null): CoreMirrorSource
    {
        return new CoreMirrorSource(new CoreVersions($this->mirror()), $installed, $this->base . '/tmp', $this->base . '/app', PackageConfig::load());
    }

    public function testVersionsChecksumsAndParts(): void
    {
        $this->serve();
        $versions = new CoreVersions($this->mirror());
        self::assertSame(['2.4.8', '2.4.9'], $versions->productVersions(), 'minified metadata expanded; betas dropped');
        self::assertSame('1.1.6', $versions->packageVersion('2.4.9', 'magento/module-re-captcha-ui'), 'through the security-package metapackage');

        $src = $this->source();
        $quote = $src->materialise('magento/module-quote', '2.4.9');
        self::assertFileExists($quote->root . '/Model/Quote.php');
        self::assertSame('mage-os', $quote->sourceType);
        self::assertSame(['mirror' => 'https://mirror.test', 'package_version' => '101.2.9', 'url' => 'https://mirror.test/q.zip'], $quote->extra);
        self::assertFileDoesNotExist($quote->tempDir . '/dist.zip', 'zips are not kept');
        $quote->release();

        $app = $src->materialise('magento/framework.app', '2.4.9');
        self::assertSame(['Http.php'], array_values(array_diff(scandir($app->root) ?: [], ['.', '..'])), 'App part without its Test/ folder');
        $app->release();
        $root = $src->materialise('magento/framework.root', '2.4.9');
        self::assertSame(['DataObject.php'], array_values(array_diff(scandir($root->root) ?: [], ['.', '..'])));
        $root->release();
        self::assertSame(['code-surface/' . \CodeSurface\App\ToolInfo::VERSION], array_values(array_unique($this->agents)));

        $this->served['https://mirror.test/q.zip'] .= 'tampered';
        try {
            $this->source()->materialise('magento/module-quote', '2.4.9');
            self::fail('a checksum mismatch must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Checksum mismatch', $e->getMessage());
        }
        self::assertSame([], glob($this->base . '/tmp/code-surface-*') ?: [], 'temp folders removed');
    }

    public function testVendorVerification(): void
    {
        $this->serve();
        $vendor = $this->base . '/app/vendor/magento/module-quote';
        mkdir($vendor . '/Model', 0777, true);
        mkdir($vendor . '/etc', 0777, true);
        $zip = new \ZipArchive();
        file_put_contents($this->base . '/q.zip', $this->served['https://mirror.test/q.zip']);
        $zip->open($this->base . '/q.zip');
        $zip->extractTo($vendor);
        $zip->close();
        file_put_contents($this->base . '/app/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-quote', 'version' => '101.2.9', 'install-path' => '../magento/module-quote'],
        ]]));
        mkdir($this->base . '/data', 0777, true);
        $pipeline = new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource($this->base . '/app', $this->base . '/tmp'), new StoreLayout($this->base . '/store'), PackageConfig::load(), \CodeSurface\Build\BuilderVersion::CURRENT, $this->base . '/data');
        $source = $this->source(new InstalledCore($this->base . '/app'));
        $paths = $pipeline->build('magento/module-quote', '2.4.9', $source);
        $header = json_decode((string) file_get_contents($paths->paths['json']), true)['source'];
        self::assertArrayNotHasKey('verified_against', $header, 'b9: the verification is per instance, in the log, never in the snapshot');
        self::assertSame('match', CoreVerificationLog::read($this->base . '/data')['magento/module-quote@2.4.9']['result']);

        file_put_contents($vendor . '/Model/Quote.php', "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment(int \$patched): object\n    {\n        return \$this;\n    }\n}\n");
        // a patched vendor/ (same version, other code) no longer fails the build: the release's snapshot, unverified
        $patched = $pipeline->build('magento/module-quote', '2.4.9', $source, $this->base . '/out');
        self::assertSame(json_decode((string) file_get_contents($paths->paths['json']), true)['items'], json_decode((string) file_get_contents($patched->paths['json']), true)['items'], 'the release\'s code either way');
        $entry = CoreVerificationLog::read($this->base . '/data')['magento/module-quote@2.4.9'];
        self::assertSame('mismatch', $entry['result']);
        self::assertSame('patched vendor (same version as the release, but the code differs)', CoreVerificationLog::describe($entry));
    }

    /** A service package installed at a newer version than the release pins is reported, not failed, and not hashed. */
    public function testServicePackageAtNewerVersionThanTheRelease(): void
    {
        $this->serve();
        $vendor = $this->base . '/app/vendor/magento/module-saas-common';
        mkdir($vendor . '/Model', 0777, true);
        mkdir($vendor . '/etc', 0777, true);
        file_put_contents($vendor . '/composer.json', '{"name": "magento/module-saas-common", "version": "103.6.1", "type": "magento2-module"}');
        file_put_contents($vendor . '/registration.php', "<?php\n");
        file_put_contents($vendor . '/etc/module.xml', '<?xml version="1.0"?><config><module name="Magento_SaasCommon"/></config>');
        file_put_contents($vendor . '/Model/Exporter.php', "<?php\nnamespace Magento\\SaasCommon\\Model;\nclass Exporter\n{\n    public function export(array \$feeds = []): void\n    {\n    }\n}\n");
        file_put_contents($this->base . '/app/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-saas-common', 'version' => '103.6.1', 'install-path' => '../magento/module-saas-common'],
        ]]));
        mkdir($this->base . '/data', 0777, true);
        $pipeline = new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource($this->base . '/app', $this->base . '/tmp'), new StoreLayout($this->base . '/store'), PackageConfig::load(), \CodeSurface\Build\BuilderVersion::CURRENT, $this->base . '/data');
        $paths = $pipeline->build('magento/module-saas-common', '2.4.9', $this->source(new InstalledCore($this->base . '/app')));
        $json = json_decode((string) file_get_contents($paths->paths['json']), true);
        self::assertArrayNotHasKey('verified_against', $json['source'], 'the build does not fail');
        self::assertSame('103.4.25', $json['source']['package_version'], 'the snapshot is the release\'s package');
        $entry = CoreVerificationLog::read($this->base . '/data')['magento/module-saas-common@2.4.9'];
        self::assertSame(['installed_version' => '103.6.1', 'release_version' => '103.4.25', 'result' => 'version-differs'], array_diff_key($entry, ['checked_at' => 1]));
        self::assertSame('installed version differs from the release (installed 103.6.1, release 103.4.25)', CoreVerificationLog::describe($entry));
    }

    public function testBuildsMustFitMemoryLimit(): void
    {
        mkdir($this->base . '/big', 0777, true);
        file_put_contents($this->base . '/big/A.php', '<?php ' . str_repeat('// x' . "\n", 300000)); // about 1.2 MB of PHP
        self::assertSame(134217728, CoreMirrorSource::limitBytes('128M'));
        self::assertSame(-1, CoreMirrorSource::limitBytes('-1'));
        CoreMirrorSource::assertFitsMemory('magento/framework.view', '2.4.9', $this->base . '/big', '4G');
        CoreMirrorSource::assertFitsMemory('magento/framework.view', '2.4.9', $this->base . '/big', '-1');
        $this->expectExceptionMessageMatches('~magento/framework.view 2.4.9 needs about \\d+ MB to build \\(1\\.\\d MB of PHP source\\); memory_limit is 64M~');
        CoreMirrorSource::assertFitsMemory('magento/framework.view', '2.4.9', $this->base . '/big', '64M');
    }

    public function testUnreachableMirrorSaysSo(): void
    {
        $client = new MirrorClient('https://mirror.invalid', null, 2, static fn () => throw new \RuntimeException('Core mirror https://mirror.invalid not reachable: could not resolve host (set CODE_SURFACE_CORE_MIRROR or config core_mirror, or check the network)'));
        self::assertFalse($client->reachable());
        $this->expectExceptionMessage('not reachable');
        $client->versions('magento/module-quote');
    }
}
