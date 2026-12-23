<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Store;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Cli\StoreCommand;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** Store prune is a dry run by default; --apply needs this instance's name and deletes only older generations. */
final class StorePruneCommandTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-prune-' . bin2hex(random_bytes(4));
        $cur = BuilderVersion::CURRENT;
        foreach ([1, 2, $cur, $cur + 1] as $g) {
            mkdir("{$this->base}/data/store/b$g/acme/pkg/1.0.0", 0777, true);
            file_put_contents("{$this->base}/data/store/b$g/acme/pkg/1.0.0/surface.json", str_repeat('x', 1000 * $g));
        }
        mkdir("{$this->base}/elsewhere");
        symlink("{$this->base}/elsewhere", "{$this->base}/data/store/b3");
        mkdir("{$this->base}/data/store/notes");
        putenv("CODE_SURFACE_DATA={$this->base}/data");
        putenv('CODE_SURFACE_INSTANCE=test-instance');
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Process\Process(['chmod', '-R', 'u+w', $this->base]))->run();
        putenv('CODE_SURFACE_DATA');
        putenv('CODE_SURFACE_INSTANCE');
        Paths::removeDir($this->base);
    }

    /** @param array<string, mixed> $options */
    private function prune(array $options = []): CommandTester
    {
        $t = new CommandTester(new StoreCommand());
        $t->execute(['action' => 'prune', '--store' => "{$this->base}/data/store"] + $options);
        return $t;
    }

    /** @return list<string> */
    private function generations(): array
    {
        $out = array_values(array_filter(scandir("{$this->base}/data/store") ?: [], static fn (string $n): bool => $n[0] === 'b'));
        sort($out, SORT_NATURAL);
        return $out;
    }

    public function testDryRunConfirmAndApply(): void
    {
        $cur = BuilderVersion::CURRENT;
        $before = $this->generations();
        $out = $this->prune()->getDisplay();
        self::assertStringContainsString("current generation b$cur", $out);
        self::assertMatchesRegularExpression('~b1 +0\.0 MB  older: would delete~', $out);
        self::assertStringContainsString('symbolic link: kept', $out);
        self::assertStringContainsString("b$cur ", $out);
        self::assertStringContainsString('current: kept', $out);
        self::assertStringContainsString('newer than this tool: kept', $out);
        self::assertStringContainsString('Dry run: nothing deleted. To delete, run on this instance: store prune --apply --confirm=test-instance', $out);
        self::assertSame($before, $this->generations(), 'dry run deletes nothing');

        $t = $this->prune(['--apply' => true]);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('--apply needs --confirm=test-instance', $t->getDisplay());
        self::assertSame(1, $this->prune(['--apply' => true, '--confirm' => 'shop-paypal'])->getStatusCode(), 'a command copied from another instance deletes nothing');
        self::assertSame($before, $this->generations());

        try {
            $this->prune(['--apply' => true, '--confirm' => 'test-instance', '--generation' => [(string) $cur]]);
            self::fail('the current generation is never pruned');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString("b$cur is not an older generation", $e->getMessage());
        }
        self::assertSame($before, $this->generations());

        $t = $this->prune(['--apply' => true, '--confirm' => 'test-instance', '--generation' => ['2']]);
        self::assertSame(0, $t->getStatusCode());
        self::assertSame(['b1', 'b3', "b$cur", 'b' . ($cur + 1)], $this->generations(), 'only the chosen generation');
        $this->prune(['--apply' => true, '--confirm' => 'test-instance']);
        self::assertSame(['b3', "b$cur", 'b' . ($cur + 1)], $this->generations(), 'every older one; the link, current and newer stay');
        self::assertDirectoryExists("{$this->base}/elsewhere");
        $log = (string) file_get_contents("{$this->base}/data/prune.log");
        self::assertMatchesRegularExpression('~^\S+Z pruned b2 \(2000 bytes\) .*/store/b2 by \S+\n\S+Z pruned b1 \(1000 bytes\) .*/store/b1 by \S+\n$~', $log);
        self::assertStringContainsString('Nothing to prune.', $this->prune()->getDisplay());
    }

    /** A folder the user cannot write stops the prune before anything is deleted, with owner, mode and who can. */
    public function testFolderNotWritableBlocksBeforeAnyDeletion(): void
    {
        if (posix_geteuid() === 0) {
            self::markTestSkipped('root can write everything');
        }
        $cur = BuilderVersion::CURRENT;
        $locked = "{$this->base}/data/store/b2/acme/pkg/diffs/0.9.0..1.0.0";
        mkdir($locked, 0777, true);
        touch("$locked/diff.json");
        chmod($locked, 02555); // like the leftover in shop-payone: no write for this user
        $before = $this->generations();

        $out = $this->prune()->getDisplay();
        self::assertStringContainsString('cannot delete 1 path(s) of these generations; a prune as', $out, 'the dry run warns');
        self::assertStringContainsString("$locked (", $out);
        self::assertStringContainsString('mode 2555; writable by root only', $out);

        $t = $this->prune(['--apply' => true, '--confirm' => 'test-instance']);
        self::assertSame(1, $t->getStatusCode());
        self::assertStringContainsString('Nothing deleted.', $t->getDisplay());
        self::assertSame($before, $this->generations(), 'b1 is not deleted either: nothing is deleted when any chosen path is blocked');
        self::assertFileDoesNotExist("{$this->base}/data/prune.log");
        try {
            (new \CodeSurface\Store\StorePrune("{$this->base}/data/store", $cur))->apply(null, "{$this->base}/data/prune.log");
            self::fail('apply must refuse');
        } catch (\CodeSurface\Store\PruneBlocked $e) {
            self::assertSame($locked, $e->blockers[0]['path']);
            self::assertSame('2555', $e->blockers[0]['mode']);
        }
        self::assertSame($before, $this->generations());

        // only b1 chosen: b2's blocked folder is not in the way
        self::assertSame(0, $this->prune(['--apply' => true, '--confirm' => 'test-instance', '--generation' => ['1']])->getStatusCode());
        chmod($locked, 02775);
        self::assertSame(0, $this->prune(['--apply' => true, '--confirm' => 'test-instance'])->getStatusCode());
        self::assertSame(['b3', "b$cur", 'b' . ($cur + 1)], $this->generations());
    }

    /** Local core files the shared core store holds with the same sha256; doctor checks the shared store. */
    public function testSharedDuplicatesAndDoctor(): void
    {
        $cur = BuilderVersion::CURRENT;
        $local = "{$this->base}/data/store/b$cur";
        $shared = "{$this->base}/shared";
        $files = [
            "b$cur/magento/module-quote/2.4.9/surface.json" => 'same',
            "b$cur/magento/module-quote/diffs/2.4.8-p5..2.4.9/diff.json" => 'same diff',
            "b$cur/magento/module-sales/2.4.9/surface.json" => 'shared version',
        ];
        $manifest = ['builder_version' => $cur, 'files' => [], 'releases' => ['2.4.8-p5', '2.4.9']];
        foreach ($files as $rel => $content) {
            mkdir(dirname("$shared/$rel"), 0777, true);
            file_put_contents("$shared/$rel", $content);
            $manifest['files'][$rel] = hash('sha256', $content);
        }
        file_put_contents("$shared/manifest.json", json_encode($manifest));
        foreach (['magento/module-quote/2.4.9/surface.json' => 'same', 'magento/module-quote/diffs/2.4.8-p5..2.4.9/diff.json' => 'same diff',
            'magento/module-sales/2.4.9/surface.json' => 'built here, differs', 'acme/checkout/3.0.3/surface.json' => 'same'] as $rel => $content) {
            if (!is_dir(dirname("$local/$rel"))) {
                mkdir(dirname("$local/$rel"), 0777, true);
            }
            file_put_contents("$local/$rel", $content);
        }
        putenv("CODE_SURFACE_CORE_STORE=$shared");
        putenv("CODE_SURFACE_SURFACES_REPO={$this->base}/no-surfaces.git");
        putenv("CODE_SURFACE_SURFACES_REPO_PRIVATE={$this->base}/no-surfaces-private.git");
        try {
            $dry = $this->prune(['--shared-duplicates' => true])->getDisplay();
            self::assertStringContainsString("2 local files (0.0 MB) are also in the shared core store $shared with the same sha256", $dry);
            self::assertStringContainsString('store prune --shared-duplicates --apply --confirm=test-instance', $dry);
            self::assertFileExists("$local/magento/module-quote/2.4.9/surface.json", 'dry run');
            self::assertSame(1, $this->prune(['--shared-duplicates' => true, '--apply' => true, '--confirm' => 'shop-paypal'])->getStatusCode());
            self::assertSame(0, $this->prune(['--shared-duplicates' => true, '--apply' => true, '--confirm' => 'test-instance'])->getStatusCode());
            self::assertDirectoryDoesNotExist("$local/magento/module-quote", 'its files went, then its empty folders');
            self::assertFileExists("$local/magento/module-sales/2.4.9/surface.json", 'a different local file stays');
            self::assertFileExists("$local/acme/checkout/3.0.3/surface.json", 'never anything outside magento/');
            self::assertStringContainsString('removed 2 local files', (string) file_get_contents("{$this->base}/data/prune.log"));

            $rc = RuntimeConfig::resolve([], ['CODE_SURFACE_SURFACES_REPO' => '/nonexistent/magento-surfaces.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/hyva-surfaces-private.git', 'CODE_SURFACE_CORE_STORE' => $shared, 'CODE_SURFACE_DATA' => "{$this->base}/data"], '/', "{$this->base}/toolset");
            $doctor = \CodeSurface\Cli\DoctorCommand::coreStoreChecks($rc);
            self::assertSame('ok', $doctor[0][1], $doctor[0][2]);
            self::assertStringContainsString("b$cur, 3 files, releases 2.4.8-p5, 2.4.9; a sample of 3 files matches the manifest", $doctor[0][2]);
            file_put_contents("$shared/b$cur/magento/module-sales/2.4.9/surface.json", 'tampered');
            self::assertSame('fail', \CodeSurface\Cli\DoctorCommand::coreStoreChecks($rc)[0][1]);
            file_put_contents("$shared/manifest.json", json_encode(['builder_version' => $cur - 1] + $manifest));
            self::assertStringContainsString('this tool reads b' . $cur . ': not used', \CodeSurface\Cli\DoctorCommand::coreStoreChecks($rc)[0][2]);
        } finally {
            putenv('CODE_SURFACE_CORE_STORE');
            putenv('CODE_SURFACE_SURFACES_REPO');
            putenv('CODE_SURFACE_SURFACES_REPO_PRIVATE');
        }
    }

    /** Local files a surfaces branch holds with the same sha256 (its manifest); stale diffs do not count. */
    public function testRepoDuplicates(): void
    {
        $cur = BuilderVersion::CURRENT;
        $local = "{$this->base}/data/store/b$cur";
        $files = ['magento/module-quote/2.4.9/surface.json' => 'same', 'magento/module-quote/diffs/2.4.8-p5..2.4.9/diff.json' => 'same diff',
            'hyva-themes/magento2-theme-module/1.5.7/surface.json' => 'same theme'];
        $w = "{$this->base}/w";
        $sha = [];
        foreach ($files + ['magento/module-sales/2.4.9/surface.json' => 'the repo\'s'] as $rel => $content) {
            foreach (["$w/$rel", "$local/$rel"] as $f) {
                is_dir(dirname($f)) || mkdir(dirname($f), 0777, true);
            }
            file_put_contents("$w/$rel", $content);
            file_put_contents("$local/$rel", isset($files[$rel]) ? $content : 'built here, differs');
            $sha[$rel] = hash('sha256', $content);
        }
        $commit = static function (int $differ) use ($w, $sha, $cur): void {
            file_put_contents("$w/manifest.json", json_encode(['builder_version' => BuilderVersion::CURRENT, 'differ_version' => $differ, 'files' => $sha, 'set' => 'magento', 'version' => '2.4.9']));
            \CodeSurface\Support\ReproducibleCommit::write(dirname($w) . '/magento-surfaces.git', "surface/magento-2.4.9", $w, 'test');
        };
        $commit(\CodeSurface\Diff\Differ::VERSION - 1);
        putenv("CODE_SURFACE_CORE_STORE={$this->base}/no-core-store");
        putenv("CODE_SURFACE_SURFACES_REPO={$this->base}/magento-surfaces.git");
        putenv("CODE_SURFACE_SURFACES_REPO_PRIVATE={$this->base}/no-surfaces-private.git");
        try {
            self::assertStringContainsString('2 local files', $this->prune(['--shared-duplicates' => true])->getDisplay(), 'an older differ: its diff is no duplicate');
            $commit(\CodeSurface\Diff\Differ::VERSION);
            $dry = $this->prune(['--shared-duplicates' => true])->getDisplay();
            self::assertStringContainsString("3 local files (0.0 MB) are also in the surfaces repos ({$this->base}/magento-surfaces.git) with the same sha256", $dry);
            self::assertSame(0, $this->prune(['--shared-duplicates' => true, '--apply' => true, '--confirm' => 'test-instance'])->getStatusCode());
            self::assertDirectoryDoesNotExist("$local/magento/module-quote");
            self::assertDirectoryDoesNotExist("$local/hyva-themes/magento2-theme-module", 'any package the repo holds');
            self::assertFileExists("$local/magento/module-sales/2.4.9/surface.json", 'a different local file stays');
        } finally {
            putenv('CODE_SURFACE_CORE_STORE');
            putenv('CODE_SURFACE_SURFACES_REPO');
            putenv('CODE_SURFACE_SURFACES_REPO_PRIVATE');
        }
    }
}
