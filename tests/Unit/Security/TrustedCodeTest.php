<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Security;

use CodeSurface\Pack\Packs;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use CodeSurface\Support\TrustedCode;
use PHPUnit\Framework\TestCase;

/** config.php and rule packs: only from places the user named, only files nobody else can write, and only what was checked. */
final class TrustedCodeTest extends TestCase
{
    private string $base;
    private string $app;
    private string $config;

    protected function setUp(): void
    {
        $base = sys_get_temp_dir() . '/code-surface-trust-' . bin2hex(random_bytes(4));
        mkdir($base . '/app/app/etc', 0755, true);
        mkdir($base . '/app/var/code-surface/pack/src', 0755, true);
        mkdir($base . '/tool', 0755, true);
        $this->base = (string) realpath($base);
        $this->app = $this->base . '/app';
        touch($this->app . '/app/etc/env.php');
        $this->config = $this->app . '/var/code-surface/config.php';
        $this->write($this->config, "<?php\n\$p = 'pa';\nreturn ['packs' => [\"{\$p}ck\"], 'store' => __DIR__ . '/s', 'build_jobs' => 2, 'core_mirror_fallback' => false];");
        $this->write($this->app . '/var/code-surface/pack/pack.php', "<?php touch('{$this->base}/ran'); return new class extends CodeSurface\\Pack\\Pack { public function id(): string { return 'acme'; } public function label(): string { return 'Acme'; } };");
        $this->write($this->app . '/var/code-surface/pack/src/A.php', "<?php\n");
    }

    protected function tearDown(): void
    {
        Packs::load([]);
        Paths::removeDir($this->base);
    }

    private function write(string $file, string $content): void
    {
        file_put_contents($file, $content);
        chmod($file, 0644);
    }

    private function refused(string $message, \Closure $run): void
    {
        try {
            $run();
            self::fail("not refused: $message");
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($message, $e->getMessage());
        }
        self::assertFileDoesNotExist($this->base . '/ran');
    }

    public function testPhpOfTheCurrentFolderIsNotRun(): void
    {
        $this->refused('CODE_SURFACE_APP_ROOT=' . $this->app, fn () => RuntimeConfig::resolve([], [], $this->app . '/var', $this->base . '/tool'));
        unlink($this->config);
        self::assertSame($this->app, RuntimeConfig::resolve([], [], $this->app . '/var', $this->base . '/tool')->appRoot, 'without a config file the folder is found as before');
    }

    public function testANamedApplicationOrTheToolsOwnIsRead(): void
    {
        $rc = RuntimeConfig::resolve(['app-root' => $this->app], [], '/', $this->base . '/tool');
        self::assertSame([$this->app . '/var/code-surface/pack'], $rc->packs, 'relative to the config file, not to the current folder');
        mkdir($this->app . '/local-packages/tool', 0755, true);
        self::assertSame($this->app, RuntimeConfig::resolve([], [], $this->base, $this->app . '/local-packages/tool')->appRoot);
        Packs::load($rc->packs, $rc->trustedOwners);
        self::assertArrayHasKey('acme', Packs::folders());
        self::assertSame([$this->app . '/var/code-surface/s', 2, false], [$rc->storePath(), $rc->buildJobs, $rc->coreMirrorFallback]);
    }

    public function testTheConfigFileIsReadNotRun(): void
    {
        foreach (["touch('{$this->base}/ran'); return [];", "return ['store' => touch('{$this->base}/ran')];", "\$x = `touch {$this->base}/ran`; return [];",
            "return ['store' => \"{\$y(touch('{$this->base}/ran'))}\"];", "if (touch('{$this->base}/ran')) { return []; }", "return new class { };", "return include '{$this->config}';", 'return ['] as $code) {
            $this->write($this->config, "<?php $code");
            $this->refused($this->config, fn () => RuntimeConfig::resolve(['app-root' => $this->app], [], '/', $this->base . '/tool'));
        }
    }

    /** The folder above a pack is often writable for the web server's group: what is loaded later is what was checked. */
    public function testAPackSwappedAfterTheCheckChangesNothing(): void
    {
        $pack = $this->app . '/var/code-surface/pack';
        $ns = 'Swap' . bin2hex(random_bytes(4));
        $loader = "<?php spl_autoload_register(static function (string \$c): void { if (str_starts_with(\$c, '$ns')) { require __DIR__ . '/src/A.php'; } }); return new class extends CodeSurface\\Pack\\Pack { public function id(): string { return 'acme'; } public function label(): string { return 'Acme'; } };";
        $this->write("$pack/pack.php", $loader);
        $this->write("$pack/src/A.php", "<?php namespace $ns; class A { const FROM = 'checked'; }");
        Packs::load([$pack]);
        self::assertSame($pack, Packs::folders()['acme'], 'shown under its own name');
        rename($pack, "$pack-old");
        mkdir("$pack/src", 0755, true);
        $this->write("$pack/pack.php", $loader);
        $this->write("$pack/src/A.php", "<?php touch('{$this->base}/ran'); namespace $ns; class A { const FROM = 'swapped'; }");
        self::assertSame('checked', constant("$ns\\A::FROM"));
        self::assertFileDoesNotExist($this->base . '/ran');
        $copy = TrustedCode::copyOf("$pack-old");
        self::assertSame(0700, fileperms($copy) & 0777);
        self::assertSame($copy, TrustedCode::copyOf("$pack-old"), 'one copy per content');
    }

    public function testFilesOthersCanWriteAreRefused(): void
    {
        chmod($this->config, 0664);
        $this->refused('chmod go-w ' . $this->config, fn () => RuntimeConfig::resolve(['app-root' => $this->app], [], '/', $this->base . '/tool'));
        $pack = $this->app . '/var/code-surface/pack';
        chmod("$pack/src/A.php", 0666);
        $this->refused("chmod go-w $pack/src/A.php", fn () => Packs::load([$pack]));
        chmod("$pack/src/A.php", 0644);
        chmod("$pack/src", 0775);
        $this->refused("chmod go-w $pack/src", fn () => Packs::load([$pack]));
        chmod("$pack/src", 0755);
        symlink($this->base . '/tool', "$pack/lib");
        $this->refused('is a link to a folder', fn () => Packs::load([$pack]));
    }

    public function testFilesOfSomebodyElseAreRefusedUnlessTheOwnerIsTrusted(): void
    {
        $foreign = null;
        foreach (['/proc/1/status', '/usr/bin/env', '/etc/hostname', '/etc/passwd'] as $f) {
            $foreign ??= is_file($f) && fileowner($f) === 0 ? $f : null;
        }
        self::assertNotNull($foreign);
        self::assertNotSame('', TrustedCode::read($foreign));
        if (TrustedCode::user() !== 0) {
            self::markTestSkipped('Needs root to make a file of another user');
        }
        chown($this->config, 12345);
        $this->refused('belongs to 12345', fn () => TrustedCode::read($this->config));
        self::assertNotSame('', TrustedCode::read($this->config, [12345]));
    }
}
