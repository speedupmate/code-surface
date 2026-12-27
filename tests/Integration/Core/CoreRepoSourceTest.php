<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Core\CoreMirrorSource;
use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreRepoSource;
use CodeSurface\Core\CoreSources;
use CodeSurface\Core\CoreVersions;
use CodeSurface\Core\InstalledCore;
use CodeSurface\Core\MirrorClient;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** The magento-sources repo as the default core source: a bare repo with one orphan branch per release. */
final class CoreRepoSourceTest extends TestCase
{
    private string $base;
    private string $bare;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-corerepo-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/work', 0777, true);
        mkdir($this->base . '/tmp', 0777, true);
        mkdir($this->base . '/app/vendor/composer', 0777, true);
        $this->git('init', '-q', '-b', 'seed');
        $quote = static fn (string $v, string $sig): array => [
            'composer.json' => '{"name": "magento/module-quote", "version": "' . $v . '"}',
            'registration.php' => "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Magento_Quote', __DIR__);\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment($sig): object\n    {\n        return \$this;\n    }\n}\n",
        ];
        $this->branch('magento-2.4.8', [['name' => 'magento/product-community-edition', 'version' => '2.4.8'], ['name' => 'magento/module-quote', 'version' => '101.2.8']], ['magento/module-quote' => $quote('101.2.8', '')]);
        $this->branch('magento-2.4.8-p1', [['name' => 'magento/product-community-edition', 'version' => '2.4.8-p1'], ['name' => 'magento/module-quote', 'version' => '101.2.8-p1']], ['magento/module-quote' => $quote('101.2.8-p1', '')]);
        $this->branch('magento-2.4.9', [['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'magento/module-quote', 'version' => '101.2.9']], ['magento/module-quote' => $quote('101.2.9', 'bool $strict')]);
        $mageos = $quote('101.2.9', 'bool $strict');
        $mageos['composer.json'] = '{"name": "mage-os/module-quote", "version": "4.2.0", "replace": {"magento/module-quote": "101.2.9"}}';
        $this->branch('mageos-4.2.0', [['name' => 'mage-os/product-community-edition', 'version' => '4.2.0'], ['name' => 'mage-os/module-quote', 'version' => '4.2.0', 'replace' => ['magento/module-quote' => '101.2.9']]], ['mage-os/module-quote' => $mageos]);
        $this->bare = $this->base . '/magento-sources.git';
        (new Process(['git', 'clone', '--quiet', '--bare', $this->base . '/work', $this->bare]))->mustRun();
        (new Process(['git', '-C', $this->bare, 'branch', '-D', 'seed']))->run();
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function git(string ...$args): void
    {
        (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', '-C', $this->base . '/work', ...$args]))->mustRun();
    }

    /** @param list<array<string, mixed>> $lock @param array<string, array<string, string>> $vendor */
    private function branch(string $name, array $lock, array $vendor): void
    {
        $this->git('checkout', '-q', '--orphan', $name);
        (new Process(['git', '-C', $this->base . '/work', 'rm', '-rq', '--cached', '--ignore-unmatch', '.']))->run();
        Paths::removeDir($this->base . '/work/vendor');
        file_put_contents($this->base . '/work/composer.json', '{"name": "test/project"}');
        file_put_contents($this->base . '/work/composer.lock', json_encode(['packages' => $lock]));
        foreach ($vendor as $pkg => $files) {
            foreach ($files as $path => $content) {
                $f = $this->base . "/work/vendor/$pkg/$path";
                is_dir(dirname($f)) || mkdir(dirname($f), 0777, true);
                file_put_contents($f, $content);
            }
        }
        $this->git('add', '-A');
        $this->git('commit', '-qm', "$name source snapshot");
    }

    /** Single files and a word search, without unpacking; a framework part is a folder of magento/framework. */
    public function testReadsCodeWithoutUnpacking(): void
    {
        $lock = [['name' => 'magento/framework', 'version' => '103.0.9']];
        $this->branch('magento-2.4.10', $lock, ['magento/framework' => ['composer.json' => '{}', 'DataObject.php' => "<?php\n// Walker\n", 'Mview/View.php' => "<?php\n// Walker\n", 'Mview/Other.php' => "<?php\n// Walkers\n"]]);
        (new Process(['git', '-C', $this->bare, 'fetch', '-q', $this->base . '/work', 'magento-2.4.10:magento-2.4.10']))->mustRun();
        $source = $this->source();
        self::assertStringContainsString('getPayment(bool $strict)', (string) $source->code('magento/module-quote', '2.4.9', 'Model/Quote.php'));
        self::assertStringContainsString('getPayment(bool $strict)', (string) $source->code('magento/module-quote', 'mageos-4.2.0', 'Model/Quote.php'));
        self::assertSame("<?php\n// Walker\n", $source->code('magento/framework.mview', '2.4.10', 'View.php'));
        self::assertSame("<?php\n// Walker\n", $source->code('magento/framework.root', '2.4.10', 'DataObject.php'));
        self::assertSame(['View.php'], $source->filesWith('magento/framework.mview', '2.4.10', 'Walker'));
        self::assertSame(['DataObject.php'], $source->filesWith('magento/framework.root', '2.4.10', 'Walker'));
        foreach ([['magento/module-quote', '2.4.9', 'No.php'], ['magento/module-none', '2.4.9', 'a.php'], ['magento/module-quote', '9.9.9', 'Model/Quote.php'], ['magento/framework.none', '2.4.10', 'View.php']] as $absent) {
            self::assertNull($source->code(...$absent));
            self::assertSame([], $source->filesWith($absent[0], $absent[1], 'Nothing'));
        }
    }

    private function source(?InstalledCore $installed = null): CoreRepoSource
    {
        return new CoreRepoSource($this->bare, $installed, $this->base . '/tmp', $this->base . '/app', PackageConfig::load());
    }

    public function testReleasesVersionsAndFilesFromGit(): void
    {
        $src = $this->source();
        self::assertTrue($src->available());
        self::assertSame(['2.4.8', '2.4.8-p1', '2.4.9', 'mageos-4.2.0'], $src->productVersions());
        self::assertSame('101.2.8-p1', $src->packageVersion('2.4.8-p1', 'magento/module-quote'));
        self::assertSame('4.2.0', $src->packageVersion('mageos-4.2.0', 'magento/module-quote'), 'mage-os/module-quote replaces magento/module-quote');
        self::assertSame(['2.4.8' => '2.4.8-p1', '2.4.9' => '2.4.9', 'mageos-4.2' => 'mageos-4.2.0'], $src->newestPerLine());

        $m = $src->materialise('magento/module-quote', '2.4.9');
        self::assertStringContainsString('bool $strict', (string) file_get_contents($m->root . '/Model/Quote.php'));
        self::assertSame(['branch' => 'magento-2.4.9', 'distribution' => 'magento', 'package' => 'magento/module-quote', 'package_version' => '101.2.9', 'repo' => 'magento-sources'], $m->extra);
        self::assertSame('magento-sources', $m->sourceType);
        self::assertMatchesRegularExpression('~^[0-9a-f]{40}$~', $m->commit);
        $m->release();
        $os = $src->materialise('magento/module-quote', 'mageos-4.2.0');
        self::assertSame(['mageos', 'mage-os/module-quote', '4.2.0'], [$os->extra['distribution'], $os->extra['package'], $os->extra['package_version']]);
        $os->release();

        // a Mage-OS release builds under the magento/* name its package replaces, and diffs against Magento
        $pipeline = new \CodeSurface\Build\BuildPipeline(\CodeSurface\Extractor\DefaultExtractors::registry(), new \CodeSurface\Source\LocalCloneSource(null, $this->base . '/tmp'), new \CodeSurface\Store\StoreLayout($this->base . '/store'), PackageConfig::load());
        $a = $pipeline->build('magento/module-quote', '2.4.9', $src, $this->base . '/s/a')->paths['json'];
        $b = $pipeline->build('magento/module-quote', 'mageos-4.2.0', $src, $this->base . '/s/b')->paths['json'];
        $diff = (new \CodeSurface\Diff\Differ(\CodeSurface\Diff\Rules\RuleBook::default()))->diff((string) file_get_contents($a), (string) file_get_contents($b));
        self::assertSame(['magento/module-quote', []], [$diff->package, $diff->items], 'the same code in both distributions');
        self::assertSame([], glob($this->base . '/tmp/code-surface-*') ?: [], 'temp folders removed');

        $r = (new CoreRangeResolver($src, '2.4.8'))->resolve();
        self::assertSame(['2.4.8', '2.4.8-p1'], [$r->from, $r->to], 'newest release of the line, from the branches');
    }

    public function testMageOsShopAndFallback(): void
    {
        file_put_contents($this->base . '/app/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'mage-os/product-community-edition', 'version' => '4.2.0'],
            ['name' => 'mage-os/module-quote', 'version' => '4.2.0', 'replace' => ['magento/module-quote' => '101.2.9'], 'install-path' => '../mage-os/module-quote'],
        ]]));
        $installed = new InstalledCore($this->base . '/app');
        self::assertSame(['mageos-4.2.0', 'mageos'], [$installed->productVersion, $installed->distribution]);
        self::assertSame('4.2.0', $installed->package('magento/module-quote')['version'], 'found under the replaced magento/* name');

        $sources = new CoreSources($this->source($installed), null);
        try {
            $sources->materialise('magento/module-quote', '2.4.10');
            self::fail('a release missing from the repo needs the opt-in fallback');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not in the core repo', $e->getMessage());
            self::assertStringContainsString('CODE_SURFACE_CORE_MIRROR_FALLBACK=1', $e->getMessage());
        }
        $mirror = new CoreMirrorSource(new CoreVersions(new MirrorClient('https://m.test', null, 5, static fn () => [200, json_encode(['packages' => ['magento/product-community-edition' => [['version' => '2.4.10', 'require' => ['magento/module-quote' => '101.2.10']]]]])])), null, $this->base . '/tmp', $this->base . '/app', PackageConfig::load());
        $withFallback = new CoreSources($this->source($installed), $mirror);
        self::assertContains('2.4.10', $withFallback->productVersions(), 'fallback releases join the list');
        self::assertSame('101.2.10', $withFallback->packageVersion('2.4.10', 'magento/module-quote'));
        self::assertSame('101.2.9', $withFallback->packageVersion('2.4.9', 'magento/module-quote'), 'the repo wins where it has the release');
    }

    /** An Adobe Commerce shop: doctor names the edition and the installed Commerce packages it skips. */
    public function testCommerceShopInDoctor(): void
    {
        file_put_contents($this->base . '/app/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'],
            ['name' => 'magento/product-enterprise-edition', 'version' => '2.4.9'],
            ['name' => 'magento/module-quote', 'version' => '101.2.9', 'install-path' => '../magento/module-quote'],
            ['name' => 'magento/module-staging', 'version' => '101.2.9', 'install-path' => '../magento/module-staging'],
            ['name' => 'magento/module-customer-segment', 'version' => '101.2.9', 'install-path' => '../magento/module-customer-segment'],
        ]]));
        mkdir($this->base . '/app/app/etc', 0777, true);
        touch($this->base . '/app/app/etc/env.php');
        $installed = new InstalledCore($this->base . '/app');
        self::assertSame(['2.4.9', 'commerce'], [$installed->productVersion, $installed->edition]);
        $rc = \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_APP_ROOT' => $this->base . '/app', 'CODE_SURFACE_CORE_REPO' => $this->bare, 'CODE_SURFACE_DATA' => $this->base . '/data'], '/', $this->base . '/toolset');
        $checks = [];
        foreach (\CodeSurface\Cli\DoctorCommand::coreRepoChecks($rc) as [$name, $status, $detail]) {
            $checks[$name] = [$status, $detail];
        }
        self::assertSame(['ok', 'Adobe Commerce 2.4.9: core checks cover open-source packages only; 2 installed Commerce packages are skipped (magento/module-customer-segment, magento/module-staging)'], $checks['core edition']);
    }
}
