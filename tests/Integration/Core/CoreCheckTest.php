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

/** A check with core: true builds the core packages the extension uses from the mirror and checks them. */
final class CoreCheckTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-corecheck-' . bin2hex(random_bytes(4));
        foreach (['app/app/etc', 'app/vendor/composer', 'app/local-packages/acme-pay/src/Model', 'tmp', 'data', 'toolset'] as $d) {
            mkdir("{$this->base}/$d", 0777, true);
        }
        touch("{$this->base}/app/app/etc/env.php");
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private static function quoteZip(string $version, string $signature): string
    {
        $f = tempnam(sys_get_temp_dir(), 'msq');
        $z = new \ZipArchive();
        $z->open($f, \ZipArchive::OVERWRITE);
        $z->addFromString('composer.json', '{"name": "magento/module-quote", "version": "' . $version . '", "type": "magento2-module", "require": {"php": "~8.3.0||~8.4.0"}}');
        $z->addFromString('registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Magento_Quote', __DIR__);\n");
        $z->addFromString('etc/module.xml', '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>');
        $z->addFromString('Model/Quote.php', "<?php\nnamespace Magento\\Quote\\Model;\n/** @deprecated Use the cart. */\nclass Quote\n{\n    public function getPayment($signature): object\n    {\n        return \$this;\n    }\n}\n");
        $z->close();
        $bytes = (string) file_get_contents($f);
        unlink($f);
        return $bytes;
    }

    public function testCoreCheckWithVendorVerification(): void
    {
        $q8 = self::quoteZip('101.2.8', '');
        $q9 = self::quoteZip('101.2.9', 'bool $strict');
        $served = [
            'https://m.test/p2/magento/product-community-edition.json' => json_encode(['packages' => ['magento/product-community-edition' => [
                ['version' => '2.4.8', 'require' => ['magento/module-quote' => '101.2.8']],
                ['version' => '2.4.9', 'require' => ['magento/module-quote' => '101.2.9']],
            ]]]),
            'https://m.test/p2/magento/module-quote.json' => json_encode(['packages' => ['magento/module-quote' => [
                ['version' => '101.2.8', 'dist' => ['url' => 'https://m.test/q8.zip', 'shasum' => sha1($q8)]],
                ['version' => '101.2.9', 'dist' => ['url' => 'https://m.test/q9.zip', 'shasum' => sha1($q9)]],
            ]]]),
            'https://m.test/q8.zip' => $q8,
            'https://m.test/q9.zip' => $q9,
        ];
        // the shop runs 2.4.9: vendor/ holds the same Quote as the mirror's 2.4.9 zip
        $vendor = "{$this->base}/app/vendor/magento/module-quote";
        file_put_contents("{$this->base}/q9.zip", $q9);
        $z = new \ZipArchive();
        $z->open("{$this->base}/q9.zip");
        $z->extractTo($vendor);
        $z->close();
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-quote', 'version' => '101.2.9', 'install-path' => '../magento/module-quote'],
        ]]));
        $ext = "{$this->base}/app/local-packages/acme-pay";
        file_put_contents("$ext/composer.json", '{"name": "acme/pay", "require": {"magento/framework": "*"}, "autoload": {"psr-4": {"Acme\\\\Pay\\\\": "src/"}}}');
        file_put_contents("$ext/src/Model/Pay.php", "<?php\nnamespace Acme\\Pay\\Model;\nclass Pay\n{\n    public function run(\\Magento\\Quote\\Model\\Quote \$quote): void\n    {\n        \$quote->getPayment();\n    }\n}\n");

        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git"], '/', "{$this->base}/toolset");
        $core = new CoreMirrorSource(
            new CoreVersions(new MirrorClient('https://m.test', null, 5, static function (string $url, ?string $to) use ($served): array {
                if (!isset($served[$url])) {
                    return [404, ''];
                }
                if ($to !== null) {
                    file_put_contents($to, $served[$url]);
                    return [200, ''];
                }
                return [200, $served[$url]];
            })),
            new InstalledCore("{$this->base}/app"),
            "{$this->base}/tmp",
            "{$this->base}/app",
            PackageConfig::load(),
        );

        $service = new CheckService($rc, "{$this->base}/app", "{$this->base}/data/store", "{$this->base}/data/checks", null, $core);
        // installed 2.4.9 is the newest of its line: the default range looks back, 2.4.8 -> 2.4.9
        $back = $service->run($ext, null, null, null, true, null, null, true);
        self::assertSame(['ran' => true, 'reason' => null, 'range' => '2.4.8..2.4.9', 'direction' => 'backward', 'source' => 'local'], $service->coreStatus);
        self::assertSame(['2.4.8', '2.4.9'], [$back[0]['report']['from'], $back[0]['report']['to']]);
        // an explicit core_from on the newest release with no older line: explicit fails, by default it is skipped with the reason
        try {
            $service->run($ext, null, null, null, true, '2.4.9');
            self::fail('explicit core_from 2.4.9: empty range');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Empty core range 2.4.9..2.4.9', $e->getMessage());
        }
        $results = $service->run($ext, null, null, null, true, '2.4.8', '2.4.9');
        self::assertSame(['ran' => true, 'reason' => null, 'range' => '2.4.8..2.4.9', 'direction' => 'override', 'source' => 'local'], $service->coreStatus);
        self::assertSame(['magento/module-quote'], array_map(static fn ($r) => $r['range']->package, $results));
        $report = $results[0]['report'];
        self::assertSame(['2.4.8', '2.4.9'], [$report['from'], $report['to']]);
        self::assertSame('method:Magento\\Quote\\Model\\Quote::getPayment', $report['findings'][0]['item']['key']);
        self::assertSame('breaking', $report['findings'][0]['severity'], 'a required parameter added breaks the call');
        self::assertArrayNotHasKey('extension_findings', $report);
        $composer = (string) file_get_contents("$ext/composer.json");
        file_put_contents("$ext/composer.json", str_replace('"magento/framework": "*"', '"magento/framework": "*", "magento/module-quote": "101.2.8", "php": "~8.1.0"', $composer));
        $own = $service->run($ext, null, null, null, true, '2.4.8', '2.4.9')[0]['report']['extension_findings'];
        self::assertSame(['extension.require.excludes-target', 'extension.require.php-excluded'], array_column($own, 'rule'));
        self::assertSame('composer.json requires magento/module-quote 101.2.8, which does not allow 101.2.9 (Magento 2.4.9).', $own[0]['message']);
        file_put_contents("$ext/composer.json", $composer);
        $service->run($ext, null, null, null, true, '2.4.8', '2.4.9'); // the report without them again, compared below
        $store = "{$this->base}/data/store/b" . \CodeSurface\Build\BuilderVersion::CURRENT . '/magento/module-quote';
        self::assertSame('match', \CodeSurface\Core\CoreVerificationLog::read("{$this->base}/data")['magento/module-quote@2.4.9']['result'], 'the installed release, verified in the log');
        self::assertArrayNotHasKey('magento/module-quote@2.4.8', \CodeSurface\Core\CoreVerificationLog::read("{$this->base}/data"));
        self::assertArrayNotHasKey('verified_against', json_decode((string) file_get_contents("$store/2.4.9/surface.json"), true)['source'], 'not in the snapshot (b9)');
        self::assertSame([], glob("{$this->base}/tmp/code-surface-*") ?: [], 'no zips or temp folders left');
        self::assertSame(['package_from' => '101.2.8', 'package_to' => '101.2.9', 'range_reason' => 'core_from 2.4.8 -> 2.4.9 (core_to)', 'verified_from' => 'unverified', 'verified_to' => 'vendor@2.4.9'], $report['core']);

        // The same core snapshots from a shared core store in a fresh instance: verified against its vendor/
        // once (logged with the snapshot's sha256), reports byte-identical to the local build's
        $gen = 'b' . \CodeSurface\Build\BuilderVersion::CURRENT;
        mkdir("{$this->base}/shared/$gen", 0777, true);
        (new \Symfony\Component\Process\Process(['cp', '-a', "{$this->base}/data/store/$gen/magento", "{$this->base}/shared/$gen/"]))->mustRun();
        mkdir("{$this->base}/data4", 0777, true);
        $rc4 = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data4", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/shared"], '/', "{$this->base}/toolset");
        $shared = new CheckService($rc4, "{$this->base}/app", "{$this->base}/data4/store", "{$this->base}/data4/checks", null, $core, false);
        $viaShared = $shared->run($ext, null, null, null, true, '2.4.8', '2.4.9');
        self::assertSame('shared', $shared->coreStatus['source']);
        self::assertSame('vendor@2.4.9', $viaShared[0]['report']['core']['verified_to'], 'verified against this instance\'s vendor/');
        self::assertSame((string) file_get_contents($results[0]['dir'] . '/check.json'), (string) file_get_contents($viaShared[0]['dir'] . '/check.json'), 'byte-identical to the local build');
        $entry = \CodeSurface\Core\CoreVerificationLog::read("{$this->base}/data4")['magento/module-quote@2.4.9'];
        self::assertSame(['match', hash_file('sha256', "{$this->base}/shared/$gen/magento/module-quote/2.4.9/surface.json")], [$entry['result'], $entry['snapshot_sha256']]);
        self::assertSame([], glob("{$this->base}/data4/store/$gen/magento/*/*/surface.json") ?: [], 'nothing core built locally');
        touch("{$this->base}/data4/core-verification.json", 1000000000);
        $shared->run($ext, null, null, null, true, '2.4.8', '2.4.9');
        clearstatcache();
        self::assertSame(1000000000, filemtime("{$this->base}/data4/core-verification.json"), 'verified once per snapshot: the second run does not verify again');

        // MCP never builds core; on a store without the core diff it names the warm command
        $cold = new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data2/store", "{$this->base}/data2/checks", $rc, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $core);
        try {
            $cold->call('check_extension', ['path' => 'local-packages/acme-pay']);
            self::fail('core not built and no Hyvä package: nothing to check');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('Magento core: not checked: core not built yet: 1 core package(s) this check needs are not in the store (magento/module-quote); run: ', $e->getMessage());
            self::assertStringContainsString('/bin/code-surface warm ' . realpath($ext), $e->getMessage());
        }
        self::assertDirectoryDoesNotExist("{$this->base}/data2/store/b" . \CodeSurface\Build\BuilderVersion::CURRENT . '/magento', 'nothing core was built');
        (new CheckService($rc, "{$this->base}/app", "{$this->base}/data2/store", "{$this->base}/data2/checks", null, $core))->run($ext, null, null, null, true, null, null, true); // what warm runs
        self::assertTrue($cold->call('check_extension', ['path' => 'local-packages/acme-pay'])['core']['ran'], 'after warm, MCP answers core from the store');

        $tools = new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data/store", "{$this->base}/data/checks", $rc, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $core);
        $answer = $tools->call('check_extension', ['path' => 'local-packages/acme-pay', 'core' => true, 'core_from' => '2.4.8', 'core_to' => '2.4.9']);
        self::assertSame([], $answer['checks'], 'no Hyvä package applies to this extension');
        self::assertSame(['from' => '2.4.8', 'to' => '2.4.9', 'reason' => 'core_from 2.4.8 -> 2.4.9 (core_to)'], $answer['core']['range']);
        self::assertTrue($answer['core']['ran']);
        $module = $answer['core']['modules'][0];
        self::assertSame(['magento/module-quote', '101.2.8..101.2.9', 1], [$module['package'], $module['package_versions'], $module['total']]);
        self::assertSame('Verified against vendor/ only for the installed release (2.4.9); other releases come from the sources repo.', $answer['core']['verification']);
        self::assertSame(['package' => 'magento/module-quote', 'range' => '2.4.8..2.4.9', 'breaking' => 1, 'possibly' => 0, 'additive' => 0], $answer['summary'][0], 'counts first');
        self::assertStringEndsWith('/check.json', $module['report_json']);
        self::assertSame(['total' => 1, 'items' => [['package' => 'magento/module-quote', 'key' => 'class:Magento\\Quote\\Model\\Quote', 'note' => 'Use the cart.', 'count' => 1,
            'at' => ['src/Model/Pay.php:5']]]], $answer['deprecated_uses'], 'deprecated in both releases');
        self::assertLessThan(\CodeSurface\Mcp\Tools::ANSWER_BUDGET, strlen((string) json_encode($answer, JSON_UNESCAPED_SLASHES)));
        $default = $tools->call('check_extension', ['path' => 'local-packages/acme-pay', 'core_from' => '2.4.8']);
        self::assertTrue($default['core']['ran'], 'core_from alone: core on without core: true');
        $off = null;
        try {
            $tools->call('check_extension', ['path' => 'local-packages/acme-pay', 'core' => false]);
        } catch (\InvalidArgumentException $e) {
            $off = $e->getMessage();
        }
        self::assertStringContainsString('Magento core: not checked: turned off', (string) $off, 'no Hyvä package and core off: nothing to check, and the answer says why');
        $plain = $tools->call('check_extension', ['path' => 'local-packages/acme-pay']);
        self::assertSame([true, 'backward', '2.4.8', '2.4.9'], [$plain['core']['ran'], $plain['core']['direction'], $plain['core']['range']['from'], $plain['core']['range']['to']], 'no arguments: core on, backward range');
        self::assertStringContainsString('backward: 2.4.9 is the newest release of the 2.4.9 line', $plain['core']['range']['reason']);
        // The shop runs module-quote at another version than 2.4.9 pins: the check uses the release's code and says so
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-quote', 'version' => '101.2.10', 'install-path' => '../magento/module-quote'],
        ]]));
        $core2 = new CoreMirrorSource(
            new CoreVersions(new MirrorClient('https://m.test', null, 5, static function (string $url, ?string $to) use ($served): array {
                if (!isset($served[$url])) {
                    return [404, ''];
                }
                if ($to !== null) {
                    file_put_contents($to, $served[$url]);
                    return [200, ''];
                }
                return [200, $served[$url]];
            })),
            new InstalledCore("{$this->base}/app"),
            "{$this->base}/tmp",
            "{$this->base}/app",
            PackageConfig::load(),
        );
        $rc3 = RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data3", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git"], '/', "{$this->base}/toolset");
        mkdir("{$this->base}/data3", 0777, true);
        $r3 = (new CheckService($rc3, "{$this->base}/app", "{$this->base}/data3/store", "{$this->base}/data3/checks", null, $core2))->run($ext, null, null, null, true, '2.4.8', '2.4.9');
        self::assertSame('installed version differs from the release (installed 101.2.10, release 101.2.9)', $r3[0]['report']['core']['vendor']);
        self::assertSame('unverified', $r3[0]['report']['core']['verified_to']);
        $a3 = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data3/store", "{$this->base}/data3/checks", $rc3, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $core2))
            ->call('check_extension', ['path' => 'local-packages/acme-pay', 'core_from' => '2.4.8', 'core_to' => '2.4.9', 'core_severity' => 'all']);
        self::assertSame(['magento/module-quote: installed version differs from the release (installed 101.2.10, release 101.2.9)'], $a3['core']['vendor_notes']);
        $answer = $tools->call('check_extension', ['path' => 'local-packages/acme-pay', 'core' => true, 'core_from' => '2.4.8']);
        self::assertSame('2.4.9', $answer['core']['range']['to'], 'core_from in an older line ends at the installed release');
        self::assertSame('breaking', $module['items'][0]['severity']);
        self::assertSame('breaking, possibly-breaking', $answer['core']['severities']);
    }
}
