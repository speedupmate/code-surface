<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** A core store build from a sources repo is deterministic, independent of the instance, and verifiable. */
final class CoreStoreBuildTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-corestore-' . bin2hex(random_bytes(4));
        foreach (['work', 'tmp', 'app/app/etc'] as $d) {
            mkdir("{$this->base}/$d", 0777, true);
        }
        touch("{$this->base}/app/app/etc/env.php");
        $this->git('init', '-q', '-b', 'seed');
        $quote = static fn (string $v, string $sig): array => [
            'composer.json' => '{"name": "magento/module-quote", "version": "' . $v . '"}',
            'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment($sig): object\n    {\n        return \$this;\n    }\n}\n",
        ];
        $framework = static fn (string $v): array => [
            'composer.json' => '{"name": "magento/framework", "version": "' . $v . '"}',
            'DataObject.php' => "<?php\nnamespace Magento\\Framework;\nclass DataObject\n{\n}\n",
            'App/Http.php' => "<?php\nnamespace Magento\\Framework\\App;\nclass Http\n{\n}\n",
        ];
        $old = ['composer.json' => '{"name": "magento/module-old", "version": "100.0.0"}', 'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Old"/></config>', 'Model/Old.php' => "<?php\nnamespace Magento\\Old\\Model;\nclass Old\n{\n}\n"];
        $this->branch('magento-2.4.8', [['name' => 'magento/product-community-edition', 'version' => '2.4.8'], ['name' => 'magento/module-quote', 'version' => '101.2.8'],
            ['name' => 'magento/framework', 'version' => '103.0.8'], ['name' => 'magento/module-old', 'version' => '100.0.0'], ['name' => 'acme/lib', 'version' => '1.0.0']],
            ['magento/module-quote' => $quote('101.2.8', ''), 'magento/framework' => $framework('103.0.8'), 'magento/module-old' => $old]);
        $this->branch('magento-2.4.9', [['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'magento/module-quote', 'version' => '101.2.9'],
            ['name' => 'magento/framework', 'version' => '103.0.9']],
            ['magento/module-quote' => $quote('101.2.9', 'bool $strict'), 'magento/framework' => $framework('103.0.9')]);
        (new Process(['git', 'clone', '--quiet', '--bare', "{$this->base}/work", "{$this->base}/sources.git"]))->mustRun();
        (new Process(['git', '-C', "{$this->base}/sources.git", 'branch', '-D', 'seed']))->run();
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    private function git(string ...$args): void
    {
        (new Process(['git', '-c', 'user.name=t', '-c', 'user.email=t@example.invalid', '-c', 'commit.gpgsign=false', '-C', "{$this->base}/work", ...$args]))->mustRun();
    }

    /** @param list<array<string, mixed>> $lock @param array<string, array<string, string>> $vendor */
    private function branch(string $name, array $lock, array $vendor): void
    {
        $this->git('checkout', '-q', '--orphan', $name);
        (new Process(['git', '-C', "{$this->base}/work", 'rm', '-rq', '--cached', '--ignore-unmatch', '.']))->run();
        Paths::removeDir("{$this->base}/work/vendor");
        file_put_contents("{$this->base}/work/composer.lock", json_encode(['packages' => $lock]));
        foreach ($vendor as $pkg => $files) {
            foreach ($files as $path => $content) {
                $f = "{$this->base}/work/vendor/$pkg/$path";
                is_dir(dirname($f)) || mkdir(dirname($f), 0777, true);
                file_put_contents($f, $content);
            }
        }
        $this->git('add', '-A');
        $this->git('commit', '-qm', $name);
    }

    /** @param list<string> $args */
    private function tool(array $args): Process
    {
        $env = ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_CORE_REPO' => "{$this->base}/sources.git", 'CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'TMPDIR' => "{$this->base}/tmp"];
        foreach (array_keys(getenv()) as $k) {
            if (str_starts_with($k, 'CODE_SURFACE_') && !isset($env[$k])) {
                $env[$k] = false;
            }
        }
        $p = new Process([PHP_BINARY, Paths::toolRoot() . '/bin/code-surface', ...$args], $this->base, $env);
        $p->setTimeout(300);
        $p->run();
        return $p;
    }

    /** @return array<string, string> relative path => sha256 */
    private static function tree(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $out[substr($f->getPathname(), strlen($root) + 1)] = hash_file('sha256', $f->getPathname());
        }
        ksort($out);
        return $out;
    }

    public function testBuildIsDeterministicAndVerifiable(): void
    {
        $a = $this->tool(['core-store', 'build', '--releases=2.4.9,2.4.8', "--out={$this->base}/a", '--jobs=2']);
        self::assertTrue($a->isSuccessful(), $a->getErrorOutput() . $a->getOutput());
        $gen = 'b' . BuilderVersion::CURRENT;
        $files = array_keys(self::tree("{$this->base}/a"));
        self::assertContains("$gen/magento/module-quote/diffs/2.4.8..2.4.9/diff.json", $files);
        self::assertContains("$gen/magento/framework.app/diffs/2.4.8..2.4.9/diff.json", $files);
        self::assertContains("$gen/magento/framework.root/diffs/2.4.8..2.4.9/diff.json", $files);
        self::assertContains("$gen/magento/module-old/2.4.8/surface.json", $files, 'a package of one release only: its snapshot');
        self::assertSame([], array_filter($files, static fn (string $f): bool => str_contains($f, '.locks') || str_contains($f, 'acme/')), 'no locks, no non-Magento packages');
        $manifest = json_decode((string) file_get_contents("{$this->base}/a/manifest.json"), true);
        self::assertSame([BuilderVersion::CURRENT, ['2.4.8', '2.4.9'], ['2.4.8..2.4.9'], []], [$manifest['builder_version'], $manifest['releases'], $manifest['diffs'], $manifest['failed']]);
        self::assertSame(['2.4.8' => 4, '2.4.9' => 3], $manifest['packages'], 'module-quote, module-old, framework.app, framework.root; 2.4.9 without module-old');
        self::assertStringNotContainsString('verified_against', (string) file_get_contents("{$this->base}/a/$gen/magento/module-quote/2.4.9/surface.json"));

        $b = $this->tool(['core-store', 'build', '--releases=2.4.8,2.4.9', "--out={$this->base}/b", '--jobs=1']);
        self::assertTrue($b->isSuccessful(), $b->getErrorOutput());
        self::assertSame(self::tree("{$this->base}/a"), self::tree("{$this->base}/b"), 'two builds (other job count, other order of --releases) are identical, manifest included');

        $ok = $this->tool(['core-store', 'verify', "--out={$this->base}/a"]);
        self::assertTrue($ok->isSuccessful(), $ok->getOutput());
        self::assertStringContainsString('OK: ' . count($manifest['files']) . ' files match the manifest', $ok->getOutput());
        file_put_contents("{$this->base}/a/$gen/magento/module-quote/2.4.9/surface.md", 'changed');
        touch("{$this->base}/a/$gen/magento/stray.json");
        $bad = $this->tool(['core-store', 'verify', "--out={$this->base}/a"]);
        self::assertFalse($bad->isSuccessful());
        self::assertStringContainsString("changed $gen/magento/module-quote/2.4.9/surface.md", $bad->getOutput());
        self::assertStringContainsString("not in the manifest: $gen/magento/stray.json", $bad->getOutput());

        $refused = $this->tool(['core-store', 'build', '--releases=2.4.9', "--out={$this->base}/c", '--packages=magento/module-staging']);
        self::assertFalse($refused->isSuccessful());
        self::assertStringContainsString('magento/module-staging is not an open-source package of these releases', $refused->getErrorOutput() . $refused->getOutput());
    }

    /** The host step builds, verifies and names the store by its manifest. */
    public function testHostScript(): void
    {
        $p = new Process(['sh', Paths::toolRoot() . '/toolset/build-core-store.sh', Paths::toolRoot(), "{$this->base}/sources.git", "{$this->base}/core", '2.4.8,2.4.9', '2'], $this->base,
            ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'TMPDIR' => "{$this->base}/tmp"]);
        $p->setTimeout(300);
        $p->run();
        self::assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());
        $ids = array_values(array_diff(scandir("{$this->base}/core") ?: [], ['.', '..']));
        self::assertCount(1, $ids);
        self::assertSame('b' . BuilderVersion::CURRENT . '-' . substr(hash_file('sha256', "{$this->base}/core/{$ids[0]}/manifest.json"), 0, 12), $ids[0]);
        self::assertStringContainsString('OK: ', $p->getOutput(), 'verified');
        (new Process(['chmod', '-R', 'u+w', "{$this->base}/core"]))->run();
    }
}
