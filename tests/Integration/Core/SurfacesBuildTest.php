<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Core;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use CodeSurface\Tests\Support\ExamplePack;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * `surfaces build` commits one reproducible branch per version (compact snapshots, the Magento diffs ending
 * at that version, a manifest), leaves proprietary packages out and lists them, and keeps private sets out of public
 * repos. Non-core sets come from the sources repo only and hold snapshots only.
 */
final class SurfacesBuildTest extends TestCase
{
    use ExamplePack;

    private string $base;
    private ?TempGitRepo $theme = null;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-surfaces-' . bin2hex(random_bytes(4));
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
        $builder = ['composer.json' => '{"name": "magento/module-page-builder", "version": "2.2.0"}', 'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_PageBuilder"/></config>'];
        $osl = ['OSL-3.0', 'AFL-3.0'];
        foreach (['2.4.8' => ['101.2.8', ''], '2.4.9' => ['101.2.9', 'bool $strict']] as $r => [$v, $sig]) {
            $this->branch("magento-$r", [['name' => 'magento/product-community-edition', 'version' => $r, 'license' => ['OSL-3.0']],
                ['name' => 'magento/module-quote', 'version' => $v, 'license' => $osl],
                ['name' => 'magento/module-page-builder', 'version' => '2.2.0', 'license' => ['proprietary']]],
                ['magento/module-quote' => $quote($v, $sig), 'magento/module-page-builder' => $builder]);
        }
        (new Process(['git', 'clone', '--quiet', '--bare', "{$this->base}/work", "{$this->base}/magento-sources.git"]))->mustRun();
        (new Process(['git', '-C', "{$this->base}/magento-sources.git", 'branch', '-D', 'seed']))->run();
    }

    protected function tearDown(): void
    {
        $this->theme?->remove();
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
        $env = ['CODE_SURFACE_PACKS' => (string) getenv('CODE_SURFACE_PACKS'), 'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_CORE_REPO_PRIVATE' => "{$this->base}/magento-sources-private.git",
            'CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/no-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-surfaces-private.git", 'TMPDIR' => "{$this->base}/tmp"];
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

    /** The error output on one line (Symfony wraps long messages). */
    private static function flat(Process $p): string
    {
        return (string) preg_replace('~\s+~', ' ', $p->getErrorOutput());
    }

    private function show(string $repo, string $spec): string
    {
        return (new Process(['git', '--git-dir=' . $repo, 'show', $spec]))->mustRun()->getOutput();
    }

    /** @return list<string> */
    private function files(string $repo, string $branch): array
    {
        return array_values(array_filter(explode("\n", (new Process(['git', '--git-dir=' . $repo, 'ls-tree', '-r', '--name-only', $branch]))->mustRun()->getOutput())));
    }

    public function testMagentoBranchesAreReproducibleAndLeaveProprietaryPackagesOut(): void
    {
        $repo = "{$this->base}/magento-surfaces.git";
        $a = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.9,2.4.8', "--repo=$repo", '--jobs=2']);
        self::assertTrue($a->isSuccessful(), $a->getErrorOutput() . $a->getOutput());
        $gen = 'b' . BuilderVersion::CURRENT;
        self::assertSame(['magento/module-quote/2.4.9/surface.json', 'magento/module-quote/diffs/2.4.8..2.4.9/diff.json', 'manifest.json'], $this->files($repo, "surface/magento-2.4.9"),
            'compact store files of the release and the diff ending at it; no markdown, no page builder');
        self::assertSame(['magento/module-quote/2.4.8/surface.json', 'manifest.json'], $this->files($repo, "surface/magento-2.4.8"));
        $surface = $this->show($repo, "surface/magento-2.4.9:magento/module-quote/2.4.9/surface.json");
        self::assertSame(1, substr_count($surface, "\n"), 'compact JSON, as in the store');

        $m = json_decode($this->show($repo, "surface/magento-2.4.9:manifest.json"), true);
        self::assertSame(['magento', '2.4.9', 'public', BuilderVersion::CURRENT, ['2.4.8..2.4.9']], [$m['set'], $m['version'], $m['class'], $m['builder_version'], $m['diffs']]);
        self::assertSame([['package' => 'magento/module-page-builder', 'reason' => 'licence proprietary: local-only']], $m['excluded']);
        self::assertSame(['magento/module-quote' => ['class' => 'public', 'licence' => ['OSL-3.0', 'AFL-3.0']]], $m['packages']);
        self::assertSame(hash('sha256', $surface), $m['files']['magento/module-quote/2.4.9/surface.json']);
        self::assertSame(['branch' => 'magento-2.4.9', 'commit' => trim((new Process(['git', '--git-dir=' . $this->base . '/magento-sources.git', 'rev-parse', 'magento-2.4.9']))->mustRun()->getOutput()), 'repo' => 'magento-sources'], $m['source']);
        self::assertArrayNotHasKey('tool_version', $m, 'a new tool version alone does not move a branch');

        $commit = static fn (string $r, string $b): string => trim((new Process(['git', '--git-dir=' . $r, 'rev-parse', $b]))->mustRun()->getOutput());
        $b = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo={$this->base}/other.git", '--jobs=1']);
        self::assertTrue($b->isSuccessful(), $b->getErrorOutput());
        self::assertSame($commit($repo, "surface/magento-2.4.9"), $commit("{$this->base}/other.git", "surface/magento-2.4.9"), 'a fresh build into another repo: the same commit id');
        $again = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"]);
        self::assertStringContainsString("unchanged surface/magento-2.4.9", $again->getOutput());
        self::assertStringContainsString('0 of 2 branches written', $again->getOutput());

        $alone = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.9', "--repo=$repo"]);
        self::assertStringContainsString("skipped surface/magento-2.4.9: it has 2.4.8..2.4.9, which this run does not build", (string) preg_replace('~\s+~', ' ', $alone->getOutput()));
        self::assertSame($commit("{$this->base}/other.git", "surface/magento-2.4.9"), $commit($repo, "surface/magento-2.4.9"), 'the branch keeps its diff');
        $replaced = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.9', "--repo=$repo", '--replace']);
        self::assertStringContainsString("wrote     surface/magento-2.4.9", $replaced->getOutput());
        self::assertSame(['magento/module-quote/2.4.9/surface.json', 'manifest.json'], $this->files($repo, "surface/magento-2.4.9"));

        $mageos = $this->tool(['surfaces', 'build', '--set=magento', '--versions=mageos-4.2.0', "--repo=$repo"]);
        self::assertStringContainsString('mageos-4.2.0 is not a Magento release in the sources repo (Mage-OS: --set=mageos)', self::flat($mageos));
    }

    public function testPackageSetsFromTheSourcesRepoAndThePrivateGuard(): void
    {
        $this->theme = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "hyva-themes/magento2-theme-module", "type": "magento2-module", "license": ["OSL-3.0"]}')
            ->write('src/registration.php', "<?php\n")
            ->write('src/ViewModel/Navigation.php', "<?php\nnamespace Hyva\\Theme\\ViewModel;\nclass Navigation\n{\n    public function items(int \$depth): array\n    {\n        return [];\n    }\n}\n")
            ->commitAndTag('1.5.7');
        $add = $this->tool(['sources', 'add', '--package=hyva-themes/magento2-theme-module', '--from=' . $this->theme->path]);
        self::assertTrue($add->isSuccessful(), $add->getErrorOutput());

        $repo = "{$this->base}/magento-surfaces.git";
        $p = $this->tool(['surfaces', 'build', '--set=hyva-theme-module', '--versions=1.5.7', "--repo=$repo"]);
        self::assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());
        $gen = 'b' . BuilderVersion::CURRENT;
        self::assertSame(['hyva-themes/magento2-theme-module/1.5.7/surface.json', 'manifest.json'], $this->files($repo, "surface/hyva-theme-module-1.5.7"), 'snapshots only');
        $surface = json_decode($this->show($repo, "surface/hyva-theme-module-1.5.7:hyva-themes/magento2-theme-module/1.5.7/surface.json"), true);
        self::assertSame(['sources-repo', 'hyva-theme-module-1.5.7'], [$surface['source']['type'], $surface['source']['branch']], 'built from the sources repo, never from a clone');
        $m = json_decode($this->show($repo, "surface/hyva-theme-module-1.5.7:manifest.json"), true);
        self::assertSame(['hyva-themes/magento2-theme-module' => ['class' => 'public', 'licence' => ['OSL-3.0']]], $m['packages']);
        self::assertSame('magento-sources', $m['source']['repo']);

        $refused = $this->tool(['surfaces', 'build', '--set=acme-checkout', '--versions=3.0.3', "--repo=$repo"]);
        self::assertFalse($refused->isSuccessful());
        self::assertStringContainsString('acme/checkout is private: it may not go into a public repo', self::flat($refused));
        $missing = $this->tool(['surfaces', 'build', '--set=acme-checkout', '--versions=3.0.3', "--repo={$this->base}/hyva-surfaces-private.git"]);
        self::assertStringContainsString('acme-checkout-3.0.3 is not a branch of', self::flat($missing), 'the private repo is allowed; the sources branch is missing here');
        self::assertSame([], glob("{$this->base}/tmp/code-surface-*") ?: [], 'temp folders removed');
    }

    /** The catalog reads the surfaces repo after the instance store; stale diffs are not used. */
    public function testCatalogReadsTheRepo(): void
    {
        $repo = "{$this->base}/magento-surfaces.git";
        $build = $this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"]);
        self::assertTrue($build->isSuccessful(), $build->getErrorOutput());
        $gen = BuilderVersion::CURRENT;
        $layer = new \CodeSurface\Store\SurfacesRepo([$repo, "{$this->base}/missing-private.git"], $gen, "{$this->base}/cache", \CodeSurface\Diff\Differ::VERSION);
        self::assertSame([$repo], $layer->available());
        $store = "{$this->base}/store";
        $catalog = new \CodeSurface\Store\StoreCatalog(new \CodeSurface\Store\StoreLayout($store), $gen, null, $layer);

        $path = $catalog->snapshotPath('magento/module-quote', '2.4.9');
        self::assertStringStartsWith("{$this->base}/cache/b$gen/", $path);
        self::assertSame($this->show($repo, "surface/magento-2.4.9:magento/module-quote/2.4.9/surface.json"), file_get_contents($path), 'the bytes of the branch');
        self::assertSame(['layer' => 'surfaces', 'repo' => $repo, 'branch' => "surface/magento-2.4.9", 'commit' => trim((new Process(['git', '--git-dir=' . $repo, 'rev-parse', "surface/magento-2.4.9"]))->mustRun()->getOutput())],
            $catalog->origin('magento/module-quote', '2.4.9'));
        self::assertTrue($catalog->isShared('magento/module-quote', '2.4.9'), 'verified against vendor/ like the core store folder');
        self::assertSame(['2.4.8', '2.4.9'], $catalog->versions('magento/module-quote'));
        self::assertSame(['magento/module-quote'], $catalog->packages());
        self::assertSame(['layer' => 'missing'], $catalog->origin('magento/module-page-builder', '2.4.9'), 'proprietary: built here');
        $diff = $catalog->diffDir('magento/module-quote', '2.4.8', '2.4.9');
        self::assertFileExists("$diff/diff.json");
        self::assertSame("$store/b$gen/magento/module-quote/diffs/2.4.9..2.4.8", $catalog->diffDir('magento/module-quote', '2.4.9', '2.4.8'), 'not in the repo: where a build writes');

        mkdir("$store/b$gen/magento/module-quote/2.4.9", 0777, true);
        file_put_contents("$store/b$gen/magento/module-quote/2.4.9/surface.json", '{}');
        self::assertSame(['layer' => 'instance'], $catalog->origin('magento/module-quote', '2.4.9'), 'the instance store comes first');

        $newer = new \CodeSurface\Store\SurfacesRepo([$repo], $gen, "{$this->base}/cache", \CodeSurface\Diff\Differ::VERSION + 1);
        self::assertTrue($newer->branches()["surface/magento-2.4.9"]['stale']);
        self::assertFalse($newer->has('magento/module-quote/diffs/2.4.8..2.4.9/diff.json'), 'a branch of an older differ: its diffs are built here');
        self::assertTrue($newer->has('magento/module-quote/2.4.9/surface.json'), 'its snapshots are used');
        self::assertCount(2, glob("{$this->base}/cache/b$gen/index-*.json") ?: [], 'one index per state of refs and differ');
    }

    /** Doctor shows the repos, stale branches and where each package of the installed release comes from. */
    public function testDoctor(): void
    {
        $repo = "{$this->base}/magento-surfaces.git";
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"])->isSuccessful());
        $gen = BuilderVersion::CURRENT;
        mkdir("{$this->base}/old");
        file_put_contents("{$this->base}/old/manifest.json", json_encode(['builder_version' => $gen, 'differ_version' => 1, 'files' => [], 'set' => 'magento', 'version' => '2.4.7']));
        \CodeSurface\Support\ReproducibleCommit::write($repo, "surface/magento-2.4.7", "{$this->base}/old", 'old differ');
        // a branch of another generation is counted, never read
        file_put_contents("{$this->base}/old/manifest.json", json_encode(['builder_version' => $gen + 1, 'differ_version' => 99, 'files' => [], 'set' => 'magento', 'version' => '2.4.6']));
        \CodeSurface\Support\ReproducibleCommit::write($repo, 'surface/magento-2.4.6', "{$this->base}/old", 'another generation');
        // the branch with the README of the repo is not data
        \CodeSurface\Support\ReproducibleCommit::write($repo, 'main', "{$this->base}/old", 'readme');
        mkdir("{$this->base}/app/vendor/composer", 0777, true);
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'magento/module-quote', 'version' => '101.2.9'],
            ['name' => 'magento/module-page-builder', 'version' => '2.2.0'], ['name' => 'hyva-themes/magento2-theme-module', 'version' => '1.5.7']]]));
        $rc = \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp",
            'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store",
            'CODE_SURFACE_SURFACES_REPO' => $repo, 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-private.git"], '/', "{$this->base}/toolset");
        $rows = [];
        foreach (\CodeSurface\Cli\DoctorCommand::surfacesChecks($rc, true) as [$name, $status, $detail]) {
            $rows[] = "$status | $name | $detail";
        }
        $commit = substr(trim((new Process(['git', '--git-dir=' . $repo, 'rev-parse', "surface/magento-2.4.9"]))->mustRun()->getOutput()), 0, 12);
        self::assertContains("ok | surfaces repo | $repo: 3 branches of b$gen, 1 of another generation (not used)", $rows);
        self::assertContains("ok | surfaces repo | {$this->base}/no-private.git: not attached", $rows);
        self::assertContains("warn | surfaces differ | surface/magento-2.4.7 (" . substr(trim((new Process(['git', '--git-dir=' . $repo, 'rev-parse', "surface/magento-2.4.7"]))->mustRun()->getOutput()), 0, 12)
            . ') was written by differ 1, this tool has differ ' . \CodeSurface\Diff\Differ::VERSION . ': its diffs are not used (built here); rebuild the branch with `surfaces build`', $rows);
        self::assertContains("ok |   magento/module-quote | 2.4.9: surfaces repo magento-surfaces surface/magento-2.4.9 ($commit)", $rows);
        self::assertContains('ok |   magento/module-page-builder | 2.4.9: local build on first use (not shared: licence proprietary: local-only)', $rows);
        self::assertContains("ok | installed core | 2.4.9, 2 packages: 1 from local build on first use (not shared: licence proprietary: local-only) (magento/module-page-builder); 1 from surfaces repo magento-surfaces surface/magento-2.4.9 ($commit)", $rows);
        self::assertContains('ok | installed hyva-themes/magento2-theme-module | 1.5.7: local build on first use', $rows);

        mkdir("{$this->base}/data/store/b$gen/hyva-themes/magento2-theme-module/1.5.7", 0777, true);
        file_put_contents("{$this->base}/data/store/b$gen/hyva-themes/magento2-theme-module/1.5.7/surface.json", '{}');
        self::assertContains(['installed hyva-themes/magento2-theme-module', 'ok', '1.5.7: instance store (built here)'], \CodeSurface\Cli\DoctorCommand::surfacesChecks($rc));
    }

    /** `repos wanted` prints plain lines from local facts; doctor names missing ones with the fetch command; clean-cache. */
    public function testReposWanted(): void
    {
        $empty = $this->tool(['repos', 'wanted']);
        self::assertSame([0, ''], [$empty->getExitCode(), $empty->getOutput()], 'no installed.json: an empty list, exit 0');

        $this->theme = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "hyva-themes/magento2-theme-module", "license": ["OSL-3.0"]}')
            ->commitAndTag('1.5.5')->write('x.txt', "x\n")->commitAndTag('1.5.7')->write('y.txt', "y\n")->commitAndTag('1.6.0-beta1');
        self::assertTrue($this->tool(['sources', 'add', '--package=hyva-themes/magento2-theme-module', '--from=' . $this->theme->path])->isSuccessful());
        mkdir("{$this->base}/app/vendor/composer", 0777, true);
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'hyva-themes/magento2-theme-module', 'version' => '1.5.5'],
            ['name' => 'acme/other', 'version' => '1.0.0']]]));
        $gen = BuilderVersion::CURRENT;
        $p = $this->tool(['repos', 'wanted']);
        self::assertSame(0, $p->getExitCode(), $p->getErrorOutput());
        self::assertSame("magento-sources hyva-theme-module-1.5.5\nmagento-sources hyva-theme-module-1.5.7\nmagento-sources magento-2.4.8\nmagento-sources magento-2.4.9\n"
            . "magento-surfaces surface/hyva-theme-module-1.5.5\nmagento-surfaces surface/hyva-theme-module-1.5.7\nmagento-surfaces surface/magento-2.4.8\nmagento-surfaces surface/magento-2.4.9\n",
            $p->getOutput(), 'the installed release and its default range; every stable theme version the instance knows; its sources (no clone)');

        $rc = \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp",
            'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store",
            'CODE_SURFACE_SURFACES_REPO' => "{$this->base}/surfaces/magento-surfaces.git", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-private.git"], '/', "{$this->base}/toolset");
        $rows = array_map(static fn (array $r): string => implode(' | ', $r), \CodeSurface\Cli\DoctorCommand::surfacesChecks($rc, true));
        $copy = "{$this->base}/surfaces/magento-surfaces.git";
        $fetch = "git --git-dir=$copy fetch --quiet --no-tags --upload-pack='git -c safe.directory=* upload-pack' /path/to/shared-repos/magento-surfaces/magento-surfaces.git '+refs/heads/surface/magento-2.4.9:refs/heads/surface/magento-2.4.9'";
        self::assertContains("  magento-surfaces surface/magento-2.4.9 | warn | $fetch", $rows);
        self::assertSame(1, count(array_filter($rows, static fn (string $r): bool => str_starts_with($r, "wanted magento-surfaces | warn | 4 wanted branch(es) not in $copy (no copy yet: git init --bare $copy first)"))));
        self::assertSame([], array_filter($rows, static fn (string $r): bool => str_starts_with($r, 'wanted magento-sources |')), 'the sources copy has them all');

        // after a fetch: the copy has them, doctor is quiet; old cache folders go
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$copy"])->isSuccessful());
        self::assertTrue($this->tool(['surfaces', 'build', '--set=hyva-theme-module', '--versions=all', "--repo=$copy"])->isSuccessful());
        self::assertSame([], array_filter(\CodeSurface\Cli\DoctorCommand::surfacesChecks($rc), static fn (array $r): bool => str_starts_with($r[0], 'wanted')));
        $cache = \CodeSurface\App\DiffServiceFactory::surfacesCache($rc);
        $layer = \CodeSurface\App\DiffServiceFactory::surfaces($rc);
        self::assertNotNull($layer);
        $live = (string) $layer->path('magento/module-quote/2.4.9/surface.json');
        foreach (["$cache/b9/x", "$cache/b$gen/0123456789ab/y", "$cache/b$gen/index-old.json"] as $f) {
            is_dir(dirname($f)) || mkdir(dirname($f), 0777, true);
            file_put_contents($f, 'old');
        }
        $clean = $this->tool(['repos', 'clean-cache']);
        $clean = new Process([PHP_BINARY, \CodeSurface\Support\Paths::toolRoot() . '/bin/code-surface', 'repos', 'clean-cache'], $this->base, ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app",
            'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_SURFACES_REPO' => $copy, 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/no-private.git"]);
        $clean->mustRun();
        self::assertStringContainsString("$cache: 3 removed, 9 bytes freed", $clean->getOutput());
        self::assertFileExists($live, 'the files of current commits stay');
        self::assertCount(1, glob("$cache/b$gen/index-*.json") ?: [], 'the current index stays');
    }

    /** mageos-4.1.0 (no replace data: the name rule) and mageos-4.2.0 (replace data, an addition, a proprietary package), both on 2.4.9. */
    private function mageosBranches(): void
    {
        $quote = static fn (string $sig): array => [
            'composer.json' => '{"name": "mage-os/module-quote", "version": "4.2.0", "replace": {"magento/module-quote": "101.2.9"}}',
            'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_Quote"/></config>',
            'Model/Quote.php' => "<?php\nnamespace Magento\\Quote\\Model;\nclass Quote\n{\n    public function getPayment($sig): object\n    {\n        return \$this;\n    }\n}\n",
        ];
        $builder = ['composer.json' => '{"name": "mage-os/module-page-builder", "version": "4.2.0"}', 'registration.php' => "<?php\n",
            'etc/module.xml' => '<?xml version="1.0"?><config><module name="Magento_PageBuilder"/></config>'];
        $ai = ['composer.json' => '{"name": "mage-os/module-ai-base", "version": "4.2.0"}', 'registration.php' => "<?php\n"];
        $product = static fn (string $v, bool $replace): array => ['name' => 'mage-os/product-community-edition', 'version' => $v, 'license' => ['OSL-3.0'], 'extra' => ['magento_version' => '2.4.9']]
            + ($replace ? ['replace' => ['magento/product-community-edition' => '2.4.9']] : []);
        // 4.1.0: a lock without replace data (as mageos-1.0.2): the name rule; 4.2.0: replace data, an addition, a proprietary package
        $this->branch('mageos-4.1.0', [$product('4.1.0', false), ['name' => 'mage-os/module-quote', 'version' => '4.1.0', 'license' => ['OSL-3.0']]],
            ['mage-os/module-quote' => $quote('bool $strict')]);
        $this->branch('mageos-4.2.0', [$product('4.2.0', true),
            ['name' => 'mage-os/module-quote', 'version' => '4.2.0', 'license' => ['OSL-3.0'], 'replace' => ['magento/module-quote' => '101.2.9']],
            ['name' => 'mage-os/module-page-builder', 'version' => '4.2.0', 'license' => ['proprietary'], 'replace' => ['magento/module-page-builder' => '2.2.0']],
            ['name' => 'mage-os/module-ai-base', 'version' => '4.2.0', 'license' => ['OSL-3.0']]],
            ['mage-os/module-quote' => $quote('bool $strict, ?string $source = null'), 'mage-os/module-page-builder' => $builder, 'mage-os/module-ai-base' => $ai]);
        (new Process(['git', '-C', "{$this->base}/work", 'push', '--quiet', "{$this->base}/magento-sources.git", 'mageos-4.1.0', 'mageos-4.2.0']))->mustRun();
    }

    /** Mage-OS branches under magento/* names, the base-release diff, licences, additions, reproducible ids. */
    public function testMageOsBranches(): void
    {
        $this->mageosBranches();

        $repo = "{$this->base}/magento-surfaces.git";
        $gen = 'b' . BuilderVersion::CURRENT;
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"])->isSuccessful());
        $p = $this->tool(['surfaces', 'build', '--set=mageos', '--versions=all', "--repo=$repo"]);
        self::assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());
        self::assertStringContainsString("wrote     surface/mage-os-4.2.0", $p->getOutput());
        self::assertSame(['magento/module-quote/diffs/2.4.9..mageos-4.2.0/diff.json', 'magento/module-quote/diffs/mageos-4.1.0..mageos-4.2.0/diff.json',
            'magento/module-quote/mageos-4.2.0/surface.json', 'manifest.json'], $this->files($repo, "surface/mage-os-4.2.0"), 'under the magento/* name; the base-release and previous-release diffs');
        self::assertSame(['magento/module-quote/diffs/2.4.9..mageos-4.1.0/diff.json', 'magento/module-quote/mageos-4.1.0/surface.json', 'manifest.json'], $this->files($repo, "surface/mage-os-4.1.0"), 'the name rule serves 4.1.0');

        $m = json_decode($this->show($repo, "surface/mage-os-4.2.0:manifest.json"), true);
        self::assertSame(['mageos', 'mageos-4.2.0', ['2.4.9..mageos-4.2.0', 'mageos-4.1.0..mageos-4.2.0']], [$m['set'], $m['version'], $m['diffs']]);
        self::assertSame(['2.4.9', false, ['mage-os/module-ai-base']], [$m['distribution']['base_release'], $m['distribution']['name_rule'], $m['distribution']['additions']]);
        self::assertSame([['package' => 'magento/module-page-builder', 'reason' => 'licence proprietary: local-only'],
            ['package' => 'mage-os/module-ai-base', 'reason' => 'Mage-OS addition: no magento/* counterpart (not compared)']], $m['excluded']);
        self::assertTrue(json_decode($this->show($repo, "surface/mage-os-4.1.0:manifest.json"), true)['distribution']['name_rule']);
        $diff = json_decode($this->show($repo, "surface/mage-os-4.2.0:magento/module-quote/diffs/2.4.9..mageos-4.2.0/diff.json"), true);
        self::assertSame(['magento/module-quote', ['method:Magento\\Quote\\Model\\Quote::getPayment']], [$diff['package']['name'], array_column($diff['items'], 'key')]);
        self::assertArrayNotHasKey('distribution', json_decode($this->show($repo, "surface/magento-2.4.9:manifest.json"), true), 'Magento manifests keep their bytes');

        $commit = static fn (string $r, string $b): string => trim((new Process(['git', '--git-dir=' . $r, 'rev-parse', $b]))->mustRun()->getOutput());
        $other = "{$this->base}/other.git";
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.9,2.4.8', "--repo=$other", '--jobs=1'])->isSuccessful());
        self::assertTrue($this->tool(['surfaces', 'build', '--set=mageos', '--versions=4.2.0,4.1.0', "--repo=$other", '--jobs=1'])->isSuccessful());
        self::assertSame($commit($repo, "surface/mage-os-4.2.0"), $commit($other, "surface/mage-os-4.2.0"), 'reproducible');
        self::assertStringContainsString('0 of 2 branches written', $this->tool(['surfaces', 'build', '--set=mageos', '--versions=all', "--repo=$repo"])->getOutput());

        // without the Magento base branch in the surfaces repo: no base-release diff
        $bare = "{$this->base}/bare.git";
        self::assertTrue($this->tool(['surfaces', 'build', '--set=mageos', '--versions=4.2.0', "--repo=$bare"])->isSuccessful());
        self::assertSame([], json_decode($this->show($bare, "surface/mage-os-4.2.0:manifest.json"), true)['diffs']);
    }

    /** Compare two releases of any distribution (CLI and MCP), one package, an extension's touchpoints. */
    public function testCompareReleases(): void
    {
        $this->mageosBranches();
        $repo = "{$this->base}/magento-surfaces.git";
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"])->isSuccessful());
        self::assertTrue($this->tool(['surfaces', 'build', '--set=mageos', '--versions=all', "--repo=$repo"])->isSuccessful());
        $ext = "{$this->base}/app/local-packages/acme-pay";
        mkdir("$ext/src", 0777, true);
        file_put_contents("$ext/composer.json", '{"name": "acme/pay", "type": "magento2-module", "require": {"magento/module-quote": "*"}}');
        file_put_contents("$ext/src/registration.php", "<?php\n"); // no framework in this fixture's releases
        file_put_contents("$ext/src/Pay.php", "<?php\nnamespace Acme\\Pay;\nclass Pay\n{\n    public function run(\\Magento\\Quote\\Model\\Quote \$quote): void\n    {\n        \$quote->getPayment(true);\n    }\n}\n");
        $rc = \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp",
            'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_CORE_REPO_PRIVATE' => '/nonexistent/p.git', 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store",
            'CODE_SURFACE_SURFACES_REPO' => $repo, 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/sp.git'], '/', "{$this->base}/toolset");
        $mcp = new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data/store", "{$this->base}/data/checks", $rc);

        // MCP, from the surfaces repo: the stored cross diff; the relation; one-side packages; additions
        $a = $mcp->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2', 'map' => true]);
        self::assertSame(['release' => 'mageos-4.2.0', 'distribution' => 'mageos', 'based_on' => '2.4.9', 'based_on_from' => 'extra.magento_version of mage-os/product-community-edition'], $a['to']);
        self::assertSame(['release' => '2.4.9', 'distribution' => 'magento'], $a['from']);
        self::assertStringStartsWith('mageos-4.2.0 is based on Magento 2.4.9 (from extra.magento_version', $a['relation'][0]);
        self::assertSame(['packages' => 2, 'differ' => 1, 'same' => 0, 'breaking' => 1, 'possibly-breaking' => 0, 'additive' => 0], $a['totals'], 'module-quote: an optional parameter added (breaking for overrides)');
        self::assertSame([['package' => 'magento/module-quote', 'items' => 1, 'by_severity' => ['additive' => 0, 'breaking' => 1, 'possibly-breaking' => 0]]], $a['items']);
        self::assertSame(['magento/module-page-builder'], $a['missing'], 'proprietary: not in the repo; MCP does not build it');
        self::assertSame(['mageos-4.2.0' => ['mage-os/module-ai-base']], $a['additions']);
        self::assertSame(['2.4.9', false, 3, ['mage-os/module-ai-base']], [$a['maps']['mageos-4.2.0']['base_release'], $a['maps']['mageos-4.2.0']['name_rule'], $a['maps']['mageos-4.2.0']['mapped'], $a['maps']['mageos-4.2.0']['additions']]);

        $one = $mcp->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2.0', 'package' => 'magento/module-quote']);
        self::assertCount(1, $one['items']);
        self::assertMatchesRegularExpression('~^changed \S+ \(.*override: breaking.*\) php-api method:Magento\\\\Quote\\\\Model\\\\Quote::getPayment params\S* .*→.* \| \S+\.php:\d+$~', $one['items'][0], 'one line: change, rating by use, what changed, place');
        self::assertSame(0, $mcp->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2.0', 'package' => 'magento/module-quote', 'change' => 'added'])['total']);
        $all = $mcp->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2.0', 'query' => 'quote::getpayment']);
        self::assertSame(1, $all['total'], 'without a package: every change that fits');
        self::assertStringStartsWith('magento/module-quote: changed ', $all['items'][0]);

        // two Mage-OS releases, and Magento → Mage-OS where no diff is stored but both snapshots are: computed
        self::assertSame(1, $mcp->call('compare_releases', ['from' => 'mageos-4.1.0', 'to' => 'mageos-4.2.0'])['totals']['differ']);
        $computed = $mcp->call('compare_releases', ['from' => '2.4.8', 'to' => 'mageos-4.2.0', 'package' => 'magento/module-quote']);
        self::assertStringContainsString(' php-api method:Magento\\Quote\\Model\\Quote::getPayment ', $computed['items'][0]);

        // the extension's touchpoints that differ
        $tp = $mcp->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2.0', 'extension' => 'local-packages/acme-pay']);
        self::assertTrue($tp['ran'], (string) ($tp['reason'] ?? ''));
        self::assertSame([['package' => 'magento/module-quote', 'file' => 'src/Pay.php', 'line' => 7, 'how' => 'instance-call', 'key' => 'method:Magento\\Quote\\Model\\Quote::getPayment', 'change' => 'changed',
            'severity' => 'additive', 'rules' => ['php-api.method.param-added-optional']]], $tp['items']);
        self::assertFileExists("{$this->base}/data/checks/acme/pay/magento/module-quote/2.4.9..mageos-4.2.0/check.json");

        // MCP never builds core: without the surfaces repo the snapshots are missing and the CLI command is named
        $bare = \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data2", 'TMPDIR' => "{$this->base}/tmp",
            'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store",
            'CODE_SURFACE_SURFACES_REPO' => '/nonexistent/s.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/sp.git'], '/', "{$this->base}/toolset");
        $cold = (new \CodeSurface\Mcp\Tools("{$this->base}/app", "{$this->base}/data2/store", "{$this->base}/data2/checks", $bare))->call('compare_releases', ['from' => '2.4.9', 'to' => 'mageos-4.2.0']);
        self::assertSame(['magento/module-page-builder', 'magento/module-quote'], $cold['missing']);
        self::assertSame('bin/code-surface compare 2.4.9 mageos-4.2.0 (CLI: builds the missing snapshots)', $cold['command']);
        self::assertSame([], glob("{$this->base}/data2/store/b*/magento/*/*/surface.json") ?: [], 'nothing built');

        // the CLI builds them and gives the same answer as the repo
        $cli = new Process([PHP_BINARY, \CodeSurface\Support\Paths::toolRoot() . '/bin/code-surface', 'compare', '2.4.9', 'mageos-4.2.0', '--json'], $this->base,
            ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data2", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git",
                'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => '/nonexistent/s.git', 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => '/nonexistent/sp.git']);
        $cli->mustRun();
        $j = json_decode($cli->getOutput(), true);
        self::assertSame([['packages' => 2, 'differ' => 1, 'same' => 1] + $a['totals'], [], ['mageos-4.2.0' => ['mage-os/module-ai-base']]], [$j['totals'], $j['missing'], $j['additions']], 'built here: page-builder too (the same in both)');
        $err = new Process([PHP_BINARY, \CodeSurface\Support\Paths::toolRoot() . '/bin/code-surface', 'compare', '2.4.9', 'mageos-4.2.0', '--package=magento/module-ai-base'], $this->base,
            ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app", 'CODE_SURFACE_DATA' => "{$this->base}/data2", 'CODE_SURFACE_CORE_REPO' => "{$this->base}/magento-sources.git", 'CODE_SURFACE_SURFACES_REPO' => '/nonexistent/s.git']);
        $err->run();
        self::assertStringContainsString('magento/module-ai-base is not a store package of both 2.4.9 and mageos-4.2.0', self::flat($err));
    }

    /** Without the sources repos, the surfaces repos give releases, packages, versions and `require`; shared builds never read them. */
    public function testSurfacesReposAlone(): void
    {
        $this->theme = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "hyva-themes/magento2-theme-module", "license": ["OSL-3.0"], "require": {"php": ">=8.1", "magento/framework": "*"}}')
            ->commitAndTag('1.5.7');
        self::assertTrue($this->tool(['sources', 'add', '--package=hyva-themes/magento2-theme-module', '--from=' . $this->theme->path])->isSuccessful());
        $repo = "{$this->base}/magento-surfaces.git";
        self::assertTrue($this->tool(['surfaces', 'build', '--set=magento', '--versions=2.4.8,2.4.9', "--repo=$repo"])->isSuccessful());
        self::assertTrue($this->tool(['surfaces', 'build', '--set=hyva-theme-module', '--versions=all', "--repo=$repo"])->isSuccessful());
        mkdir("{$this->base}/app/vendor/composer", 0777, true);
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'magento/module-quote', 'version' => '101.2.9']]]));
        $rc = fn (string $sources): \CodeSurface\Runtime\RuntimeConfig => \CodeSurface\Runtime\RuntimeConfig::resolve([], ['CODE_SURFACE_APP_ROOT' => "{$this->base}/app",
            'CODE_SURFACE_DATA' => "{$this->base}/data", 'TMPDIR' => "{$this->base}/tmp", 'CODE_SURFACE_CORE_REPO' => $sources, 'CODE_SURFACE_CORE_REPO_PRIVATE' => "{$this->base}/none.git",
            'CODE_SURFACE_CORE_STORE' => "{$this->base}/no-core-store", 'CODE_SURFACE_SURFACES_REPO' => $repo, 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "{$this->base}/none.git"], '/', "{$this->base}/toolset");
        $alone = $rc("{$this->base}/none.git");
        $core = \CodeSurface\Core\CoreSources::forRuntime($alone);
        $full = \CodeSurface\Core\CoreSources::forRuntime($rc("{$this->base}/magento-sources.git"));

        self::assertSame(['2.4.8', '2.4.9'], $core->productVersions());
        self::assertSame($full->storePackages('2.4.9'), $core->storePackages('2.4.9'), 'the same packages, the proprietary one included');
        foreach (['magento/module-quote', 'magento/module-none'] as $p) {
            self::assertSame($full->packageVersion('2.4.9', $p), $core->packageVersion('2.4.9', $p));
        }
        self::assertSame('licence proprietary: local-only', $core->unavailable('2.4.9', 'magento/module-page-builder'));
        self::assertNull($full->unavailable('2.4.9', 'magento/module-page-builder'), 'can be built from the sources repo');
        $range = (new \CodeSurface\Core\CoreRangeResolver($core, $core->installedVersion()))->resolve();
        self::assertSame(['2.4.8', '2.4.9'], [$range->from, $range->to]);
        try {
            $core->materialise('magento/module-page-builder', '2.4.9');
            self::fail('no code to build from');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('not in the surfaces repos (licence proprietary: local-only)', $e->getMessage());
        }

        $c = (new \CodeSurface\Compare\ReleaseCompare($alone, $alone->appRoot, $alone->store(), true))->compare('2.4.8', '2.4.9');
        self::assertSame([['magento/module-quote'], ['magento/module-page-builder' => 'licence proprietary: local-only'], []], [array_column($c['packages'], 'package'), $c['unavailable'], $c['missing']]);

        // which package of a release has something, without its code
        $mcp = new \CodeSurface\Mcp\Tools("{$this->base}/app", $alone->store(), "{$this->base}/data/checks", $alone);
        $found = $mcp->call('get_surface', ['version' => '2.4.9', 'query' => 'quote::GETPAYMENT']);
        self::assertSame([1, 1], [$found['total'], $found['packages_without_data']]);
        self::assertStringStartsWith('magento/module-quote: php-api method:Magento\Quote\Model\Quote::getPayment public (bool $strict', $found['items'][0]);
        $none = $mcp->call('get_surface', ['version' => '2.4.9', 'query' => 'no such thing']);
        self::assertSame([0, ['magento/module-page-builder']], [$none['total'], $none['packages_without_data']]);
        self::assertStringContainsString('not what a method does', $none['limits']);
        self::assertStringContainsString('most specific', $none['hint']);
        self::assertStringContainsString('declares it', $mcp->call('get_surface', ['version' => '2.4.9', 'query' => 'Child::getPayment'])['inherited']);
        self::assertSame(['php-api' => 1], $mcp->call('get_surface', ['version' => '2.4.9', 'query' => 'quote::getpayment', 'kind' => 'layout'])['found_in_other_kinds']);
        self::assertSame('No name has all words; these lines have them in their details.', $mcp->call('get_surface', ['version' => '2.4.9', 'query' => 'getpayment strict'])['matched']);
        // several versions in one call: the same line once, with the versions that have it
        foreach ([['version' => '2.4.8,2.4.9'], ['version' => 'all', 'package' => 'magento/module-quote']] as $in) {
            $both = $mcp->call('get_surface', $in + ['query' => 'quote::getpayment']);
            self::assertSame([isset($in['package']) ? '2.4.8..2.4.9' : '2.4.8, 2.4.9', 2], [$both['versions'], $both['total']]);
            self::assertStringEndsWith('| in 2.4.8', $both['items'][0]);
            self::assertStringEndsWith('| in 2.4.9', $both['items'][1]);
        }
        try {
            $mcp->call('get_surface', ['version' => 'all', 'query' => 'getpayment']);
            self::fail('every package of every release is too much for one call');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('with package and version "all"', $e->getMessage());
        }

        $config = \CodeSurface\Package\PackageConfig::load();
        $surfaces = \CodeSurface\App\DiffServiceFactory::surfaces($alone);
        $repos = \CodeSurface\App\AppContext::sourcesRepos($alone);
        $theme = (new \CodeSurface\Source\SourceResolver(null, $config, null, null, $repos, null, false, $surfaces))->for('hyva-themes/magento2-theme-module');
        self::assertInstanceOf(\CodeSurface\Source\SurfacesSource::class, $theme);
        self::assertSame(['1.5.7'], $theme->tags());
        self::assertEquals(['php' => '>=8.1', 'magento/framework' => '*'], json_decode((string) $theme->file('1.5.7', 'composer.json'), true)['require']);
        self::assertNull($theme->file('1.5.7', 'README.md'));

        // a pack's data file goes along (here a private package's README)
        $own = 'acme/checkout';
        $clone = TempGitRepo::create($this->base)->write('composer.json', '{"name": "' . $own . '"}')->write('README.md', "# Acme\n\n## Known differences\n\n- `X`\n")->commitAndTag('1.0.2');
        self::assertTrue($this->tool(['sources', 'add', "--package=$own", '--from=' . $clone->path])->isSuccessful());
        $private = "{$this->base}/hyva-surfaces-private.git";
        $p = $this->tool(['surfaces', 'build', '--set=acme-checkout', '--versions=all', "--repo=$private"]);
        self::assertTrue($p->isSuccessful(), $p->getErrorOutput() . $p->getOutput());
        $layer = new \CodeSurface\Store\SurfacesRepo([$private], BuilderVersion::CURRENT, "{$this->base}/cache-private", \CodeSurface\Diff\Differ::VERSION);
        self::assertStringContainsString('Known differences', (string) (new \CodeSurface\Source\SurfacesSource($layer, $own))->file('1.0.2', 'README.md'));
        $clone->remove();

        $rows = array_map(static fn (array $r): string => implode(' | ', $r), [...\CodeSurface\Cli\DoctorCommand::coreRepoChecks($alone), ...\CodeSurface\Cli\DoctorCommand::surfacesChecks($alone)]);
        self::assertContains("core repo | ok | {$this->base}/none.git: not attached (optional); releases come from the surfaces repos: 2.4.8, 2.4.9", $rows);
        self::assertSame([], array_values(array_filter($rows, static fn (string $r): bool => str_contains($r, '| warn |'))), 'a complete setup');

        // a private package installed, no private repos: the surfaces repo is asked for, the optional sources repo is not
        file_put_contents("{$this->base}/app/vendor/composer/installed.json", json_encode(['packages' => [
            ['name' => 'magento/product-community-edition', 'version' => '2.4.9'], ['name' => 'acme/checkout', 'version' => '3.0.3']]]));
        $wanted = array_values(array_filter(array_column(\CodeSurface\Cli\DoctorCommand::surfacesChecks($alone), 0), static fn (string $n): bool => str_starts_with($n, 'wanted')));
        self::assertSame(['wanted hyva-surfaces-private'], $wanted);

        $this->expectExceptionMessage('shared builds read the sources repos only');
        (new \CodeSurface\Source\SourceResolver(null, $config, null, null, $repos, null, true, $surfaces))->for('hyva-themes/magento2-theme-module');
    }
}
