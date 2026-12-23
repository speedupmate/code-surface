<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Runtime;

use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** Precedence option > env > config file > default; dev clone vs toolset defaults. */
final class RuntimeConfigTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-rc-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/app/app/etc', 0777, true);
        touch($this->base . '/app/app/etc/env.php');
        mkdir($this->base . '/app/pub/sub', 0777, true);
        mkdir($this->base . '/toolset', 0777, true);
        mkdir($this->base . '/devclone/.git', 0777, true);
        $this->base = (string) realpath($this->base);
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testToolsetDefaultsFromCurrentDirectory(): void
    {
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', ], $this->base . '/app/pub/sub', $this->base . '/toolset');
        $app = $this->base . '/app';
        self::assertFalse($rc->devClone);
        self::assertSame($app, $rc->appRoot);
        self::assertSame("$app/var/code-surface", $rc->dataDir);
        self::assertSame("$app/var/code-surface/store", $rc->storePath());
        self::assertSame("$app/var/code-surface/checks", $rc->checksPath());
        self::assertSame("$app/var/code-surface/hyva-docs", $rc->docs);
        self::assertSame(["$app/local-packages"], $rc->clones);
        self::assertSame('default', $rc->origins['data_dir']);
        self::assertFalse(is_dir("$app/var/code-surface"), 'resolving creates nothing');
        $rc->store();
        self::assertSame(02070, fileperms("$app/var/code-surface") & 02070, 'data folder is group-writable and setgid (other bits follow the umask)');
    }

    public function testDevCloneKeepsItsOwnVarFolder(): void
    {
        $rc = RuntimeConfig::resolve(['app-root' => $this->base . '/app'], [], '/', $this->base . '/devclone');
        self::assertTrue($rc->devClone);
        self::assertSame($this->base . '/devclone/var/store', $rc->storePath());
        self::assertSame($this->base . '/devclone/.knowledge/hyva-docs', $rc->docs);
    }

    public function testPrecedence(): void
    {
        $app = $this->base . '/app';
        mkdir("$app/var/code-surface", 0777, true);
        file_put_contents("$app/var/code-surface/config.php", "<?php return ['store' => '/cfg/store', 'checks' => '/cfg/checks', 'clones' => ['/cfg/clones'], 'clone_paths' => ['acme/x' => '/cfg/x']];");
        $env = ['CODE_SURFACE_APP_ROOT' => $app, 'CODE_SURFACE_STORE' => '/env/store'];
        $rc = RuntimeConfig::resolve(['store' => '/opt/store'], $env, '/', $this->base . '/toolset');
        self::assertSame('/opt/store', $rc->storePath());
        self::assertSame('option', $rc->origins['store']);
        self::assertSame('env CODE_SURFACE_APP_ROOT', $rc->origins['app_root']);
        $rc = RuntimeConfig::resolve([], $env, '/', $this->base . '/toolset');
        self::assertSame('/env/store', $rc->storePath());
        self::assertSame('/cfg/checks', $rc->checksPath(), 'config file under the app data folder is read');
        self::assertSame(['/cfg/clones'], $rc->clones);
        self::assertSame(['acme/x' => '/cfg/x'], $rc->clonePaths);
        $rc = RuntimeConfig::resolve([], $env + ['CODE_SURFACE_CLONES' => '/a:/b', 'CODE_SURFACE_DATA' => '/d'], '/', $this->base . '/toolset');
        self::assertSame(['/a', '/b'], $rc->clones);
        self::assertSame('/d', $rc->dataDir);
        self::assertSame('/d/hyva-docs', $rc->docs);
    }

    public function testExplicitConfigFileCanNameTheAppRoot(): void
    {
        file_put_contents($this->base . '/c.php', "<?php return ['app_root' => '" . $this->base . "/app'];");
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_CONFIG' => $this->base . '/c.php'], '/', $this->base . '/toolset');
        self::assertSame($this->base . '/app', $rc->appRoot);
        self::assertSame('config', $rc->origins['app_root']);
    }

    public function testNoAppRootMeansNoStore(): void
    {
        $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', ], '/', $this->base . '/toolset');
        self::assertNull($rc->appRoot);
        $this->expectException(\RuntimeException::class);
        $rc->store();
    }

    public function testNoDataPathDerivedFromToolRootOutsideRuntimeConfig(): void
    {
        $hits = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/src', \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!str_ends_with((string) $f, '.php') || str_contains((string) $f, '/src/Runtime/')) {
                continue;
            }
            if (preg_match("~toolRoot\\(\\)\\s*\\.\\s*'/(var|\\.knowledge)~", (string) file_get_contents((string) $f)) === 1) {
                $hits[] = (string) $f;
            }
        }
        self::assertSame([], $hits);
    }

    public function testSharedReposDefaultBesideAnInstalledToolsetElseInTheDataFolder(): void
    {
        $tool = $this->base . "/toolsets/code-surface/abc";
        $beside = $this->base . "/toolsets/magento-surfaces/magento-surfaces.git";
        mkdir($tool, 0777, true);
        mkdir($beside, 0777, true);
        $rc = RuntimeConfig::resolve([], ["CODE_SURFACE_DATA" => $this->base . "/data"], $this->base, $tool);
        self::assertSame($beside, $rc->surfacesRepo);
        self::assertSame($this->base . "/data/shared/magento-sources/magento-sources.git", $rc->coreRepo, "not beside the toolset");
        self::assertNull($rc->coreStore);
    }

    public function testAMissingSourcesRepoIsNamedInTheError(): void
    {
        $resolver = new \CodeSurface\Source\SourceResolver(null, \CodeSurface\Package\PackageConfig::load(), $this->base,
            sourcesRepos: [\CodeSurface\Package\Sharing::PUBLIC => $this->base . '/none.git']);
        $this->expectExceptionMessage('neither the surfaces repos nor ' . $this->base . '/none.git have any, or they are missing. Clone the data repos');
        $resolver->for('hyva-themes/magento2-default-theme');
    }
}
