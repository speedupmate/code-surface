<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Build\BuildPipeline;
use CodeSurface\Cli\SourcesCommand;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\LocalCloneSource;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Source\SourcesRepoSource;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\TempGitRepo;
use CodeSurface\Tests\Support\ExamplePack;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Process\Process;

/**
 * `sources add` writes one reproducible branch per stable tag into the repo of the package's sharing class;
 * without a clone, the resolver reads the sources repo, and a snapshot built from it equals one built from the clone.
 */
final class SourcesRepoTest extends TestCase
{
    use ExamplePack;

    private string $base;
    private TempGitRepo $theme;
    private TempGitRepo $checkout;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-sourcesrepo-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/tmp', 0777, true);
        $block = static fn (string $sig): string => "<?php\nnamespace Hyva\\Theme\\ViewModel;\nclass Navigation\n{\n    public function items($sig): array\n    {\n        return [];\n    }\n}\n";
        $this->theme = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "hyva-themes/magento2-theme-module", "type": "magento2-module", "license": ["OSL-3.0"]}')
            ->write('src/registration.php', "<?php\n")
            ->write('src/etc/module.xml', "<?xml version=\"1.0\"?>\n<config><module name=\"Hyva_Theme\"/></config>\n")
            ->write('src/ViewModel/Navigation.php', $block('int $depth'))
            ->commitAndTag('1.3.24')
            ->write('src/ViewModel/Navigation.php', $block('int $depth, bool $cached'))
            ->commitAndTag('1.5.7')
            ->write('README.md', "beta\n")
            ->commitAndTag('1.6.0-beta1');
        $this->checkout = TempGitRepo::create($this->base)
            ->write('composer.json', '{"name": "acme/checkout", "license": "See LICENSE.md or https://hyva.io/license"}')
            ->write('src/registration.php', "<?php\n")
            ->commitAndTag('3.0.3');
    }

    protected function tearDown(): void
    {
        $this->theme->remove();
        $this->checkout->remove();
        Paths::removeDir($this->base);
    }

    /** @param array<string, string> $options */
    private function add(array $options): CommandTester
    {
        $t = new CommandTester(new SourcesCommand());
        $t->execute(['action' => 'add'] + $options);
        return $t;
    }

    private function git(string $repo, string ...$args): string
    {
        return trim((new Process(['git', '--git-dir=' . $repo, ...$args]))->mustRun()->getOutput());
    }

    public function testAddReadAndGuard(): void
    {
        $repo = $this->base . '/magento-sources.git';
        $out = $this->add(['--package' => 'hyva-themes/magento2-theme-module', '--from' => $this->theme->path, '--repo' => $repo])->getDisplay();
        self::assertStringContainsString('hyva-themes/magento2-theme-module: 2 stable tags into ' . $repo . ' (public), 2 branches written, 0 unchanged', $out);
        self::assertSame("hyva-theme-module-1.3.24\nhyva-theme-module-1.5.7", $this->git($repo, 'for-each-ref', '--format=%(refname:short)', 'refs/heads'));
        self::assertSame('{"packages":[{"license":["OSL-3.0"],"name":"hyva-themes/magento2-theme-module","version":"1.5.7"}]}', $this->git($repo, 'show', 'hyva-theme-module-1.5.7:composer.lock'));
        self::assertSame((new Process(['git', '-C', $this->theme->path, 'rev-parse', '1.5.7^{tree}']))->mustRun()->getOutput(),
            (new Process(['git', '--git-dir=' . $repo, 'rev-parse', 'hyva-theme-module-1.5.7:vendor/hyva-themes/magento2-theme-module']))->mustRun()->getOutput(), 'the tag\'s exact tree');
        $commit = $this->git($repo, 'rev-parse', 'hyva-theme-module-1.5.7');
        self::assertStringContainsString('2 branches written, 0 unchanged', $this->add(['--package' => 'hyva-themes/magento2-theme-module', '--from' => $this->theme->path, '--repo' => $this->base . '/other.git'])->getDisplay());
        self::assertSame($commit, $this->git($this->base . '/other.git', 'rev-parse', 'hyva-theme-module-1.5.7'), 'reproducible: the same commit id in another repo');
        self::assertStringContainsString('0 branches written, 2 unchanged', $this->add(['--package' => 'hyva-themes/magento2-theme-module', '--from' => $this->theme->path, '--repo' => $repo])->getDisplay());

        try {
            $this->add(['--package' => 'acme/checkout', '--from' => $this->checkout->path, '--repo' => $repo]);
            self::fail('a private package must not go into the public repo');
        } catch (\InvalidArgumentException $e) {
            self::assertSame('acme/checkout is private: it may not go into a public repo', $e->getMessage());
        }
        $private = $this->base . '/magento-sources-private.git';
        self::assertStringContainsString('(private), 1 branches written', $this->add(['--package' => 'acme/checkout', '--from' => $this->checkout->path, '--repo' => $private])->getDisplay());

        // an instance without clones reads the sources repos
        $resolver = new SourceResolver(null, PackageConfig::load(), null, null, ['public' => $repo, 'private' => $private], $this->base . '/tmp');
        $source = $resolver->for('hyva-themes/magento2-theme-module');
        self::assertInstanceOf(SourcesRepoSource::class, $source);
        self::assertSame(['1.3.24', '1.5.7'], $source->tags());
        self::assertStringContainsString('magento2-theme-module', (string) $source->file('1.5.7', 'composer.json'));
        self::assertSame(['3.0.3'], $resolver->for('acme/checkout')->tags(), 'a private package from the private repo');

        // with the clone in reach: an instance reads the clone, a shared build (surfaces repo) the sources repo only
        $locator = new \CodeSurface\Source\CloneLocator(dirname($this->theme->path));
        $repos = ['public' => $repo, 'private' => $private];
        self::assertInstanceOf(\CodeSurface\Source\ClonePathSource::class, (new SourceResolver($locator, PackageConfig::load(), null, null, $repos, $this->base . '/tmp'))->for('hyva-themes/magento2-theme-module'));
        self::assertInstanceOf(SourcesRepoSource::class, (new SourceResolver($locator, PackageConfig::load(), null, null, $repos, $this->base . '/tmp', true))->for('hyva-themes/magento2-theme-module'));
        try {
            (new SourceResolver($locator, PackageConfig::load(), null, null, ['public' => $this->base . '/none.git'], $this->base . '/tmp', true))->for('magewirephp/magewire');
            self::fail('a shared build never falls back to a clone or a public URL');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('shared builds read the sources repos only', $e->getMessage());
        }

        $pipeline = new BuildPipeline(DefaultExtractors::registry(), new LocalCloneSource(null, $this->base . '/tmp'), new StoreLayout($this->base . '/store'), PackageConfig::load());
        $fromRepo = json_decode((string) file_get_contents($pipeline->build('hyva-themes/magento2-theme-module', '1.5.7', $source, $this->base . '/a')->paths['json']), true);
        $fromClone = json_decode((string) file_get_contents($pipeline->build('hyva-themes/magento2-theme-module', '1.5.7', $this->theme->path, $this->base . '/b')->paths['json']), true);
        self::assertSame($fromClone['items'], $fromRepo['items'], 'the same surface as from the clone');
        self::assertSame($fromClone['source']['tree'], $fromRepo['source']['tree']);
        self::assertSame([], glob($this->base . '/tmp/code-surface-*') ?: [], 'temp folders removed');
    }
}
