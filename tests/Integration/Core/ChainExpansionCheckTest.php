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

/**
 * With core checks on, the framework part an inherited member lives in is added to the run, checked like the
 * others, listed as added_for_chains; the caps are reported; two clean runs give the same reports.
 */
final class ChainExpansionCheckTest extends TestCase
{
    private string $base;
    private RuntimeConfig $rc;
    private CoreMirrorSource $core;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-chaincheck-' . bin2hex(random_bytes(4));
        foreach (['app/app/etc', 'app/vendor/composer', 'app/local-packages/acme-pay/src/Model', 'tmp', 'toolset'] as $d) {
            mkdir("{$this->base}/$d", 0777, true);
        }
        touch("{$this->base}/app/app/etc/env.php");
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [['name' => 'magento/product-community-edition', 'version' => '2.4.9']]]));
        $ext = "{$this->base}/app/local-packages/acme-pay";
        file_put_contents("$ext/composer.json", '{"name": "acme/pay", "require": {"magento/module-quote": "*"}, "autoload": {"psr-4": {"Acme\\\\Pay\\\\": "src/"}}}');
        file_put_contents("$ext/src/Model/Pay.php", "<?php\nnamespace Acme\\Pay\\Model;\nclass Pay\n{\n    public function run(\\Magento\\Quote\\Model\\Quote \$quote): int\n    {\n        return \$quote->getPayment()->getId() + \$quote->getId();\n    }\n}\n");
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
            $z->setMtimeName($path, 946684800); // fixed: entries otherwise carry the current time, and two runs got other zips (sha1)
        }
        $z->close();
        $bytes = (string) file_get_contents($f);
        unlink($f);
        return $bytes;
    }

    /** @return array<string, string> */
    private static function served(): array
    {
        $quote = static fn (string $v): string => self::zip([
            'composer.json' => '{"name": "magento/module-quote", "version": "' . $v . '", "type": "magento2-module"}',
            'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nuse Magento\\Framework\\Model\\AbstractModel;\nclass Quote extends AbstractModel\n{\n    public function getPayment(): Quote\\Payment\n    {\n    }\n}\n",
            'Model/Quote/Payment.php' => "<?php\nnamespace Magento\\Quote\\Model\\Quote;\nclass Payment extends \\Magento\\Framework\\Model\\AbstractModel\n{\n}\n",
        ]);
        $framework = static fn (string $v, string $ret): string => self::zip([
            'composer.json' => '{"name": "magento/framework", "version": "' . $v . '", "type": "magento2-library"}',
            'Model/AbstractModel.php' => "<?php\nnamespace Magento\\Framework\\Model;\nabstract class AbstractModel extends \\Magento\\Framework\\DataObject\n{\n    public function getId()$ret\n    {\n    }\n}\n",
            'DataObject.php' => "<?php\nnamespace Magento\\Framework;\nclass DataObject\n{\n}\n",
        ]);
        $z = ['q8' => $quote('101.2.8'), 'q9' => $quote('101.2.9'), 'f8' => $framework('103.0.8', ''), 'f9' => $framework('103.0.9', ': ?int')];
        $out = [
            'https://m.test/p2/magento/product-community-edition.json' => json_encode(['packages' => ['magento/product-community-edition' => [
                ['version' => '2.4.8', 'require' => ['magento/module-quote' => '101.2.8', 'magento/framework' => '103.0.8']],
                ['version' => '2.4.9', 'require' => ['magento/module-quote' => '101.2.9', 'magento/framework' => '103.0.9']],
            ]]]),
            'https://m.test/p2/magento/module-quote.json' => json_encode(['packages' => ['magento/module-quote' => [
                ['version' => '101.2.8', 'dist' => ['url' => 'https://m.test/q8.zip', 'shasum' => sha1($z['q8'])]],
                ['version' => '101.2.9', 'dist' => ['url' => 'https://m.test/q9.zip', 'shasum' => sha1($z['q9'])]],
            ]]]),
            'https://m.test/p2/magento/framework.json' => json_encode(['packages' => ['magento/framework' => [
                ['version' => '103.0.8', 'dist' => ['url' => 'https://m.test/f8.zip', 'shasum' => sha1($z['f8'])]],
                ['version' => '103.0.9', 'dist' => ['url' => 'https://m.test/f9.zip', 'shasum' => sha1($z['f9'])]],
            ]]]),
        ];
        foreach ($z as $name => $bytes) {
            $out["https://m.test/$name.zip"] = $bytes;
        }
        return $out;
    }

    /** @param array<string, string> $env @return list<array{range: \CodeSurface\Check\Range, dir: string, report: array<string, mixed>}> */
    private function check(string $data, array $env = []): array
    {
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => $data, 'TMPDIR' => "{$this->base}/tmp"] + $env + ['CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git"], '/', "{$this->base}/toolset");
        $served = self::served();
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
        $this->rc = $rc;
        $this->core = $core;
        return (new CheckService($rc, "{$this->base}/app", "$data/store", "$data/checks", null, $core))->run("{$this->base}/app/local-packages/acme-pay", null, null, null, true, '2.4.8', '2.4.9');
    }

    public function testAddsTheDeclaringFrameworkPart(): void
    {
        $results = $this->check("{$this->base}/data1");
        $byPackage = [];
        foreach ($results as $r) {
            $byPackage[$r['range']->package] = $r['report'];
        }
        self::assertSame(['magento/module-quote', 'magento/framework.model'], array_keys($byPackage), 'the module the extension requires, then the part added for chains');
        $model = $byPackage['magento/framework.model'];
        self::assertSame(['method:Magento\\Framework\\Model\\AbstractModel::getId'], array_values(array_unique(array_map(static fn ($f) => $f['item']['key'], $model['findings']))));
        self::assertSame(['chained-call', 'instance-call'], array_map(static fn ($f) => $f['usage']['how'], $model['findings']), 'the chain and the inherited call, rated like any package');
        self::assertSame([['classes' => ['Magento\\Framework\\Model\\AbstractModel'], 'package' => 'magento/framework.model', 'round' => 1, 'usages' => 2]], $model['added_for_chains']);
        self::assertSame(['cap_hit' => null, 'max_packages' => 10, 'max_rounds' => 3, 'rounds' => 1, 'unresolved' => []], $model['chain_expansion']);
        self::assertSame($model['added_for_chains'], $byPackage['magento/module-quote']['added_for_chains'], 'run-wide, in every report');
        self::assertStringContainsString('added for chains and inherited members: Magento\\Framework\\Model\\AbstractModel', $model['core']['range_reason']);
        self::assertArrayNotHasKey('structural', $model['unmatched']['groups']);

        $answer = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data1/store", "{$this->base}/data1/checks", $this->rc, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $this->core))
            ->call('check_extension', ['path' => 'local-packages/acme-pay', 'core' => true, 'core_from' => '2.4.8', 'core_to' => '2.4.9']);
        self::assertSame([['package' => 'magento/framework.model', 'for' => ['Magento\\Framework\\Model\\AbstractModel']]], $answer['core']['added_for_chains']);
        self::assertSame(['package' => 'magento/framework.model', 'range' => '2.4.8..2.4.9', 'breaking' => 0, 'possibly' => 0, 'additive' => 2, 'added_for_chains' => true], $answer['summary'][1]);
        self::assertArrayNotHasKey('chain_cap', $answer['core']);

        $strip = static fn (array $rs): array => array_map(static fn ($r) => $r['report'], $rs);
        // a second clean run (fresh store) gives the same reports
        $again = $this->check("{$this->base}/data2");
        self::assertEquals($strip($results), $strip($again));

        // The core part of that store as a shared core store: a fresh instance answers core from it through MCP
        // without building anything core locally, and its reports are byte-identical to the local ones
        $gen = 'b' . \CodeSurface\Build\BuilderVersion::CURRENT;
        mkdir("{$this->base}/shared/$gen", 0777, true);
        (new \Symfony\Component\Process\Process(['cp', '-a', "{$this->base}/data1/store/$gen/magento", "{$this->base}/shared/$gen/"]))->mustRun();
        $sharedEnv = ['CODE_SURFACE_CORE_STORE' => "{$this->base}/shared"];
        $rc6 = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data6", 'TMPDIR' => "{$this->base}/tmp"] + $sharedEnv, '/', "{$this->base}/toolset");
        self::assertSame("{$this->base}/shared", $rc6->coreStore);
        $viaMcp = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data6/store", "{$this->base}/data6/checks", $rc6, \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $this->core))
            ->call('check_extension', ['path' => 'local-packages/acme-pay', 'core_from' => '2.4.8', 'core_to' => '2.4.9']);
        self::assertSame([true, 'shared'], [$viaMcp['core']['ran'], $viaMcp['core']['source']], 'MCP answers core from the shared store, no warm needed');
        self::assertSame([['package' => 'magento/framework.model', 'for' => ['Magento\\Framework\\Model\\AbstractModel']]], $viaMcp['core']['added_for_chains']);
        self::assertSame([], glob("{$this->base}/data6/store/$gen/magento/*/*/surface.json") ?: [], 'no core snapshot written locally');
        $sharedRun = $this->check("{$this->base}/data7", $sharedEnv);
        self::assertEquals($strip($results), $strip($sharedRun), 'reports identical with and without the shared store');
        foreach ($sharedRun as $r) {
            self::assertSame((string) file_get_contents("{$this->base}/data1/checks/acme/pay/{$r['range']->package}/2.4.8..2.4.9/check.json"), (string) file_get_contents($r['dir'] . '/check.json'), 'byte-identical: ' . $r['range']->package);
        }
        self::assertSame([], glob("{$this->base}/data7/store/$gen/magento/*/*/surface.json") ?: []);

        // the caps are config; a cap hit is reported with the classes left unresolved
        $capped = $this->check("{$this->base}/data3", ['CODE_SURFACE_CHAIN_PACKAGES' => '0']);
        $report = $capped[0]['report'];
        self::assertSame(['magento/module-quote'], array_map(static fn ($r) => $r['range']->package, $capped));
        self::assertSame([], $report['added_for_chains']);
        self::assertSame(['cap_hit' => 'packages', 'max_packages' => 0, 'max_rounds' => 3, 'rounds' => 1, 'unresolved' => ['Magento\\Framework\\Model\\AbstractModel']], $report['chain_expansion']);
        self::assertSame(['package-not-in-run' => 1], $report['unmatched']['reasons']);
        self::assertSame(1, $report['unmatched']['groups']['structural'] ?? null, 'the chain; the inherited call keeps its fallback match in module-quote');
        $md = (string) file_get_contents($capped[0]['dir'] . '/check.md');
        self::assertStringContainsString('package-not-in-run', $md);
        self::assertStringContainsString('cap', $md);

        // module-quote built but the chain-added framework.model not: MCP reports no partial core
        $this->check("{$this->base}/data5", ['CODE_SURFACE_CHAIN_PACKAGES' => '0']);
        $mcp = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data5/store", "{$this->base}/data5/checks", $this->rc = RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data5", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git"], '/', "{$this->base}/toolset"), \CodeSurface\Mcp\Tools::ANSWER_BUDGET, $this->core));
        try {
            $mcp->call('check_extension', ['path' => 'local-packages/acme-pay', 'core_from' => '2.4.8', 'core_to' => '2.4.9']);
            self::fail('no Hyvä package and core rolled back: nothing to check');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('core not built yet: 1 core package(s) this check needs are not in the store (magento/framework.model)', $e->getMessage());
            self::assertStringContainsString('--core-from=2.4.8 --core-to=2.4.9', $e->getMessage());
        }

        $rounds = $this->check("{$this->base}/data4", ['CODE_SURFACE_CHAIN_ROUNDS' => '0']);
        self::assertSame('rounds', $rounds[0]['report']['chain_expansion']['cap_hit']);
    }
}
