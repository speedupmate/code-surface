<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Toolset;

use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use CodeSurface\Tests\Support\ExamplePack;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * The tool runs from a read-only copy (like /opt/toolsets/code-surface/<version>/, no .git) against
 * a synthetic application found through CODE_SURFACE_APP_ROOT, and writes only to the application's data folder
 * (var/code-surface) and the temp root.
 */
final class ReadOnlyToolsetTest extends TestCase
{
    use ExamplePack;

    private const PACKAGE = 'acme/checkout';

    private string $base;
    private string $tool;
    private string $app;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-toolset-' . bin2hex(random_bytes(4));
        $this->tool = $this->base . '/toolset/abc123def456';
        $this->app = $this->base . '/app';
        mkdir($this->tool, 0777, true);
        foreach (['bin', 'src', 'config', 'vendor', 'composer.json'] as $part) {
            (new Process(['cp', '-a', Paths::toolRoot() . '/' . $part, $this->tool . '/']))->mustRun();
        }
        mkdir($this->app . '/app/etc', 0777, true);
        file_put_contents($this->app . '/app/etc/env.php', "<?php return [];\n");
        mkdir($this->app . '/local-packages', 0777, true);
        mkdir($this->app . '/var', 0777, true); // every Magento application has var/
        mkdir($this->base . '/tmp', 0777, true); // private TMPDIR: a concurrent tool run also uses the shared temp folder
        $this->package();
        $this->extension();
        $this->base = (string) realpath($this->base);
        $this->tool = (string) realpath($this->tool);
        $this->app = (string) realpath($this->app);
        (new Process(['chmod', '-R', 'a-w', $this->tool]))->mustRun();
    }

    protected function tearDown(): void
    {
        (new Process(['chmod', '-R', 'u+w', $this->base]))->run();
        Paths::removeDir($this->base);
    }

    public function testRunsFromReadOnlyCopyAndWritesOnlyTheDataFolder(): void
    {
        $toolBefore = self::listing($this->tool);
        $appBefore = self::listing($this->app);
        $tempBefore = $this->tempEntries();

        $doctor = json_decode($this->tool(['doctor', '--json']), true);
        self::assertTrue($doctor['ok'], json_encode($doctor['checks']));
        self::assertSame('toolset', $doctor['settings']['mode']);
        self::assertSame($this->app . '/var/code-surface/store', $doctor['settings']['store']);
        self::assertSame('env CODE_SURFACE_APP_ROOT', $doctor['settings']['origins']['app_root']);

        $this->tool(['build', self::PACKAGE, '1.0.0']);
        $diff = $this->tool(['diff', self::PACKAGE, '1.0', '2.0']);
        self::assertStringContainsString('2.0 resolved to 2.0.1', $diff);
        $check = $this->tool(['check', $this->app . '/local-packages/acme-ext']);
        self::assertMatchesRegularExpression('~1\.0\.0\.\.2\.0\.1: [1-9]\d* findings~', $check);

        $mcp = $this->mcp([
            ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 't', 'version' => '1']]],
            ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'],
            ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'check_extension', 'arguments' => ['path' => 'local-packages/acme-ext']]],
            ['jsonrpc' => '2.0', 'id' => 4, 'method' => 'tools/call', 'params' => ['name' => 'list_versions', 'arguments' => new \stdClass()]],
        ]);
        self::assertNotEmpty($mcp[2]['result']['tools']);
        self::assertFalse($mcp[3]['result']['isError'], $mcp[3]['result']['content'][0]['text']);
        self::assertSame('2.0.1', json_decode($mcp[3]['result']['content'][0]['text'], true)['checks'][0]['to']);
        $runtime = json_decode($mcp[4]['result']['content'][0]['text'], true)['runtime'];
        self::assertSame(['toolset', 'missing'], [$runtime['mode'], $runtime['notes']]);

        self::assertSame($toolBefore, self::listing($this->tool), 'the toolset copy is unchanged');
        $new = array_keys(array_diff_key(self::listing($this->app), $appBefore));
        self::assertNotEmpty($new);
        foreach ($new as $path) {
            self::assertStringStartsWith('var/code-surface', $path, "written outside the data folder: $path");
        }
        self::assertFileExists($this->app . '/var/code-surface/store/b' . \CodeSurface\Build\BuilderVersion::CURRENT . '/' . self::PACKAGE . '/diffs/1.0.0..2.0.1/diff.json');
        self::assertFileExists($this->app . '/var/code-surface/checks/acme/ext/' . self::PACKAGE . '/1.0.0..2.0.1/check.json');
        $report = json_decode((string) file_get_contents($this->app . '/var/code-surface/checks/acme/ext/' . self::PACKAGE . '/1.0.0..2.0.1/check.json'), true);
        self::assertSame([self::PACKAGE], $report['unmatched']['checked_packages']);
        self::assertSame('2.0.1', $report['source']['newest_tag'], 'the report names the newest tag the clone had');
        self::assertSame(['1.0' => ['local' => '1.0.0', 'remote' => null], '2.0' => ['local' => '2.0.1', 'remote' => null]], $report['source']['lines'], 'per line of the range, remote unknown here');
        self::assertSame($report['unmatched']['total'], array_sum($report['unmatched']['groups']));
        self::assertSame(02070, fileperms($this->app . '/var/code-surface') & 02070, 'setgid and group rwx (other bits follow the umask)');
        self::assertSame([], array_values(array_diff($this->tempEntries(), $tempBefore)), 'materialised versions are removed');
    }

    /** Two checks at once on a fresh store build each snapshot and diff once and both succeed. */
    public function testConcurrentChecksShareTheStore(): void
    {
        $procs = [];
        foreach ([1, 2] as $n) {
            $p = new Process(['php', $this->tool . '/bin/code-surface', 'check', $this->app . '/local-packages/acme-ext', '--no-core'], $this->base, $this->env());
            $p->setTimeout(300);
            $p->start();
            $procs[$n] = $p;
        }
        $out = [];
        foreach ($procs as $n => $p) {
            $p->wait();
            self::assertTrue($p->isSuccessful(), "check $n: " . $p->getErrorOutput() . $p->getOutput());
            $out[$n] = $p->getOutput();
        }
        self::assertSame($out[1], $out[2], 'both answer the same');
        self::assertMatchesRegularExpression('~1\.0\.0\.\.2\.0\.1: [1-9]\d* findings~', $out[1]);
        $gen = $this->app . '/var/code-surface/store/b' . \CodeSurface\Build\BuilderVersion::CURRENT;
        self::assertSame(['1.0.0', '2.0.1', 'diffs'], array_values(array_diff(scandir("$gen/" . self::PACKAGE) ?: [], ['.', '..'])));
        self::assertDirectoryExists("$gen/.locks");
        foreach (glob("$gen/.locks/*.lock") ?: [] as $lock) {
            self::assertSame('0664', substr(sprintf('%o', fileperms($lock)), -4), 'every writer can take the lock');
        }
    }

    /** A lock held past store_lock_timeout: the check skips that package as busy instead of failing. */
    public function testHeldLockTimesOut(): void
    {
        $store = $this->app . '/var/code-surface/store';
        mkdir($store, 0777, true);
        $lock = new \CodeSurface\Store\StoreLock($store, \CodeSurface\Build\BuilderVersion::CURRENT, 1);
        $out = $lock->run('snapshot:' . self::PACKAGE . '@1.0.0', function (): string {
            $p = new Process(['php', $this->tool . '/bin/code-surface', 'check', $this->app . '/local-packages/acme-ext', '--no-core'], $this->base, ['CODE_SURFACE_STORE_LOCK_TIMEOUT' => '1'] + $this->env());
            $p->setTimeout(120);
            $p->run();
            self::assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());
            return $p->getOutput();
        });
        self::assertStringContainsString(self::PACKAGE . ' skipped: Another process is building snapshot:' . self::PACKAGE . '@1.0.0 (waited 1 s; store_lock_timeout)', $out);
        self::assertFileDoesNotExist($store . '/b' . \CodeSurface\Build\BuilderVersion::CURRENT . '/' . self::PACKAGE . '/1.0.0/surface.json');
        $again = $this->tool(['check', $this->app . '/local-packages/acme-ext', '--no-core']);
        self::assertMatchesRegularExpression('~1\.0\.0\.\.2\.0\.1: [1-9]\d* findings~', $again, 'once the lock is free the check builds it');
    }

    /** @param list<string> $args */
    private function tool(array $args): string
    {
        $p = new Process(['php', $this->tool . '/bin/code-surface', ...$args], $this->base, $this->env());
        $p->setTimeout(300);
        $p->run();
        self::assertTrue($p->isSuccessful(), implode(' ', $args) . ': ' . $p->getErrorOutput() . $p->getOutput());
        return $p->getOutput();
    }

    /** @param list<array<string, mixed>> $messages @return array<int, array<string, mixed>> */
    private function mcp(array $messages): array
    {
        $p = new Process(['php', $this->tool . '/bin/code-surface', 'mcp'], $this->base, $this->env());
        $p->setInput(implode("\n", array_map('json_encode', $messages)) . "\n");
        $p->setTimeout(300);
        $p->mustRun();
        $out = [];
        foreach (array_filter(explode("\n", $p->getOutput())) as $line) {
            $r = json_decode($line, true);
            $out[$r['id']] = $r;
        }
        return $out;
    }

    /** @return array<string, string|false> */
    private function env(): array
    {
        $env = [];
        foreach (array_keys(getenv()) as $k) {
            if (str_starts_with($k, 'CODE_SURFACE_')) {
                $env[$k] = false;
            }
        }
        // The synthetic app has the test user's own group, which ai is not in; real instances use www-data.
        $me = (string) (posix_getpwuid(posix_geteuid())['name'] ?? get_current_user());
        // never the host's shared core store: the synthetic app must not depend on what the instance has attached
        return ['CODE_SURFACE_PACKS' => (string) getenv('CODE_SURFACE_PACKS'), 'CODE_SURFACE_CORE_REPO_PRIVATE' => '/nonexistent/magento-sources-private.git', 'CODE_SURFACE_APP_ROOT' => $this->app, 'CODE_SURFACE_WRITERS' => $me, 'TMPDIR' => $this->base . '/tmp', 'CODE_SURFACE_CORE_STORE' => $this->base . '/no-core-store', 'CODE_SURFACE_SURFACES_REPO' => $this->base . '/no-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => $this->base . '/no-surfaces-private.git'] + $env;
    }

    /** relative path => size:mtime of every file and folder. @return array<string, string> */
    private static function listing(string $root): array
    {
        $out = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $out[substr((string) $f, strlen($root) + 1)] = $f->isDir() ? 'dir' : $f->getSize() . ':' . $f->getMTime();
        }
        ksort($out);
        return $out;
    }

    /** @return list<string> */
    private function tempEntries(): array
    {
        return array_values(array_diff(scandir($this->base . '/tmp') ?: [], ['.', '..']));
    }

    /** A tiny package with tags 1.0.0, 2.0.0, 2.0.1 (synthetic, written for this repo). */
    private function package(): void
    {
        $r = TempGitRepo::create($this->app . '/local-packages');
        $r->write('composer.json', '{"name": "' . self::PACKAGE . '", "type": "magento2-module"}')
            ->write('src/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Checkout', __DIR__);\n")
            ->write('src/etc/module.xml', "<?xml version=\"1.0\"?>\n<config><module name=\"Acme_Checkout\"/></config>\n")
            ->write('src/Model/Form.php', "<?php\nnamespace Acme\\Checkout\\Model;\nclass Form\n{\n    public function submit(array \$data): void\n    {\n    }\n}\n")
            ->commitAndTag('1.0.0')
            ->write('src/Model/Form.php', "<?php\nnamespace Acme\\Checkout\\Model;\nclass Form\n{\n    public function submit(array \$data, bool \$strict): bool\n    {\n        return \$strict;\n    }\n}\n")
            ->commitAndTag('2.0.0')
            ->write('README.md', "x\n")
            ->commitAndTag('2.0.1');
    }

    private function extension(): void
    {
        $dir = $this->app . '/local-packages/acme-ext';
        mkdir($dir . '/src/Model', 0777, true);
        file_put_contents($dir . '/composer.json', '{"name": "acme/ext", "type": "magento2-module", "require": {"' . self::PACKAGE . '": "^1.0 || ^2.0"}}');
        file_put_contents($dir . '/src/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Ext', __DIR__);\n");
        file_put_contents($dir . '/src/Model/MyForm.php', "<?php\nnamespace Acme\\Ext\\Model;\nclass MyForm extends \\Acme\\Checkout\\Model\\Form\n{\n    public function submit(array \$data): void\n    {\n    }\n}\n");
    }
}
