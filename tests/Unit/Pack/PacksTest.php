<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Pack;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Build\ExtractorRunner;
use CodeSurface\Diff\ChainPlanner;
use CodeSurface\Diff\CoverageUnknown;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Package\KnownPackages;
use CodeSurface\Pack\Packs;
use CodeSurface\Runtime\RuntimeConfig;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\GoldenTestCase;
use CodeSurface\Tests\Support\SnapshotJson as S;

/** Rule packs: loading them, and what the tool does without the ones it knows of. */
final class PacksTest extends GoldenTestCase
{
    private const EXAMPLE = __DIR__ . '/../../fixtures/pack';
    private string $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/code-surface-packs-' . bin2hex(random_bytes(4));
        mkdir($this->base . '/etc', 0777, true);
    }

    protected function tearDown(): void
    {
        Packs::load([]);
        Paths::removeDir($this->base);
    }

    public function testBuiltInPacksAndANamedPackAddsItsPackages(): void
    {
        self::assertSame(['mage-os', 'hyva-theme', 'magewire'], array_map(static fn ($p) => $p->id(), Packs::active()));
        self::assertNotContains('acme/checkout', KnownPackages::all());
        Packs::load([self::EXAMPLE]);
        self::assertSame(['acme-checkout', 'mage-os', 'hyva-theme', 'magewire'], array_map(static fn ($p) => $p->id(), Packs::active()));
        self::assertSame(['acme-checkout' => self::EXAMPLE], Packs::folders());
        self::assertContains('acme/checkout', KnownPackages::all());
        self::assertSame([['1.3.16', '3.0.0']], ChainPlanner::load()->plan('acme/checkout', ['1.3.16', '3.0.0'], 'pairs'));
        self::assertNotSame([], ChainPlanner::load()->plan('magewirephp/magewire', ['1.13.4', '3.7.2'], 'pairs'), 'the pairs of the built-in packs stay');
    }

    public function testAFolderWithoutAPackOrNamedTwiceIsRefused(): void
    {
        foreach ([[[$this->base], 'No rule pack in'], [[self::EXAMPLE, self::EXAMPLE], 'named twice']] as [$folders, $message]) {
            try {
                Packs::load($folders);
                self::fail($message);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
        file_put_contents($this->base . '/pack.php', '<?php return [];');
        $this->expectExceptionMessage('must return a CodeSurface\Pack\Pack');
        Packs::load([$this->base]);
    }

    public function testAPackNeedsThePacksItBuildsOn(): void
    {
        file_put_contents($this->base . '/pack.php', "<?php return new class extends CodeSurface\\Pack\\Pack { public function id(): string { return 'acme'; } public function label(): string { return 'Acme'; } public function requires(): array { return ['magewire', 'acme-base']; } };");
        $this->expectExceptionMessage('The rule pack acme needs acme-base (setting packs)');
        Packs::load([$this->base]);
    }

    public function testRangesOfAPackageOthersBuildOnFollowItsMajor(): void
    {
        $tags = ['hyva-themes/magento2-theme-module' => ['1.0.0', '2.0.0'], 'magewirephp/magewire' => ['1.13.3', '1.13.4', '3.7.2', '3.8.1']];
        $requires = ['1.0.0' => ['magewirephp/magewire' => '^1.13'], '2.0.0' => ['magewirephp/magewire' => '~3.7.2']];
        $r = new \CodeSurface\Check\RangeResolver(static fn (string $p): array => $tags[$p] ?? [], static fn (string $p, string $t): array => $requires[$t] ?? []);
        $ranges = $r->resolve(['hyva-themes/magento2-theme-module' => '^1.0 || ^2.0']);
        self::assertSame([['hyva-themes/magento2-theme-module', '1.0.0', '2.0.0'], ['magewirephp/magewire', '1.13.4', '3.7.2']], array_map(static fn ($x): array => [$x->package, $x->from, $x->to], $ranges));
        self::assertSame('Magewire requirement of hyva-themes/magento2-theme-module changes from ^1.13 (1.0.0) to ~3.7.2 (2.0.0)', $ranges[1]->reason);
    }

    /** Data kinds and JavaScript names of a known pack stay known without it: data is the same with and without the pack. */
    public function testKindsAndApiRootsOfAMissingPack(): void
    {
        self::assertSame(['acl', 'config', 'cron', 'db-schema', 'di', 'graphql', 'hyva-checkout', 'js-events', 'layout', 'magento-events', 'magewire', 'php-api', 'queue', 'routes', 'templates', 'webapi'], \CodeSurface\Snapshot\Kind::ids());
        self::assertSame(['hyva', 'hyvaCheckout', 'Magewire'], \CodeSurface\Extractor\JsEvents\Patterns::apiRoots());
        self::assertSame(\CodeSurface\Snapshot\Kind::from('magewire'), \CodeSurface\Snapshot\Kind::from('magewire'));
        $this->expectException(\ValueError::class);
        \CodeSurface\Snapshot\Kind::from('acme');
    }

    public function testAPackNamesKindsUsagesAndEvents(): void
    {
        file_put_contents($this->base . '/pack.php', "<?php return new class extends CodeSurface\\Pack\\Pack { public function id(): string { return 'acme'; } public function label(): string { return 'Acme'; } "
            . "public function kinds(): array { return ['acme-kind' => ['call']]; } public function hows(): array { return ['acme-send' => ['channel' => 'acme', 'sends' => true], 'acme-listen' => ['channel' => 'acme', 'sends' => false]]; } };");
        Packs::load([$this->base]);
        self::assertContains('acme-kind', \CodeSurface\Snapshot\Kind::ids());
        self::assertSame([\CodeSurface\Diff\Usage::Call], RuleBook::default()->usages(\CodeSurface\Snapshot\Kind::from('acme-kind'), 'x'));
        $raw = static fn (string $how, string $event): \CodeSurface\Check\RawUsage => new \CodeSurface\Check\RawUsage($how, "::$event", \CodeSurface\Diff\Usage::Call, 'a.php', 1, ['event' => $event]);
        $c = new \CodeSurface\Check\UnmatchedClassifier([], [], [], [], [$raw('acme-send', 'saved'), $raw('acme-listen', 'saved'), $raw('acme-send', 'other')]);
        self::assertSame(['own', 'name:acme-event'], [$c->group($raw('acme-send', 'saved')), $c->group($raw('acme-send', 'other'))]);
        self::assertSame('acme-send', (new \CodeSurface\Check\Usage('a/b', 'acme-kind', 'k', \CodeSurface\Diff\Usage::Call, 'a.php', 1, 'acme-send'))->how);
    }

    public function testSetting(): void
    {
        file_put_contents($this->base . '/config.php', "<?php return ['packs' => ['/a', '/b']];");
        $packs = fn (?string $env): array => RuntimeConfig::resolve([], ['CODE_SURFACE_CONFIG' => $this->base . '/config.php'] + ($env === null ? [] : ['CODE_SURFACE_PACKS' => $env]), $this->base)->packs;
        self::assertSame(['/a', '/b'], $packs(null));
        self::assertSame(['/c', '/d'], $packs('/c:/d'));
        self::assertSame([], $packs('none'));
    }

    /** Data written without the pack has the same header as with it; a package that needs the pack is not built without it. */
    public function testReaderOfAMissingPack(): void
    {
        self::assertSame(['hyva-checkout'], array_keys(Packs::missing()));
        BuilderVersion::assertConsistent(DefaultExtractors::registry()->versions(), BuilderVersion::map());
        file_put_contents($this->base . '/composer.json', '{"name": "acme/x"}');
        file_put_contents($this->base . '/registration.php', "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_X', __DIR__);\n");
        $run = fn () => (new ExtractorRunner())->run(self::tree($this->base), DefaultExtractors::registry()->ordered());
        self::assertSame([], $run()->itemsByExtractor['hyva-checkout']);
        file_put_contents($this->base . '/etc/hyva_checkout.xml', '<config/>');
        $this->expectExceptionMessage('Building acme/x needs the Hyvä Checkout rule pack (setting packs): etc/hyva_checkout.xml');
        $run();
    }

    public function testCoverageWithoutAPackIsUnknownWithTheReason(): void
    {
        $m = [['php-api', 'method:Acme\\F::a', S::method()]];
        $doc = (new Differ(RuleBook::default()))->diff(S::make('1.0.0', $m, ['magewirephp/magewire' => '^1.13']), S::make('2.0.0', [], ['magewirephp/magewire' => '~3.7']));
        (new CoverageUnknown())->enrich($doc);
        self::assertSame(CoverageUnknown::REASON, $doc->coverageUnresolved);
        self::assertSame(['unknown'], array_map(static fn ($i) => $i->coverage?->verdict, $doc->items));
        self::assertTrue(CoverageUnknown::stillHolds(CoverageUnknown::REASON), 'the stored diff is not built again until there is a pack');
        self::assertFalse(CoverageUnknown::stillHolds('No x version satisfies y'));

        $same = (new Differ(RuleBook::default()))->diff(S::make('1.0.0', $m), S::make('2.0.0', []));
        (new CoverageUnknown())->enrich($same);
        self::assertNull($same->coverageLayer, 'no Magewire major crossed: no coverage');
    }

    public function testAPackageOfAMissingPackIsNamed(): void
    {
        self::assertSame('the Hyvä Checkout rule pack (hyva-checkout) is not installed (setting packs)', Packs::neededFor('hyva-themes/magento2-hyva-checkout'));
        self::assertNull(Packs::neededFor('magewirephp/magewire'));
    }
}
