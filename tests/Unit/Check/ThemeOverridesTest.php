<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\Checker;
use CodeSurface\Check\CheckRun;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\NewVersion;
use CodeSurface\Check\TemplateUsages;
use CodeSurface\Check\Theme;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\Templates\TemplatesExtractor;
use CodeSurface\Pack\HyvaTheme\HyvaThemePack as Hyva;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** The templates a theme overrides are checked against the original: the parent theme's, else the module's. */
final class ThemeOverridesTest extends TestCase
{
    private const SHOP = __DIR__ . '/../../fixtures/check/theme-shop';
    private const CHILD = self::SHOP . '/app/design/frontend/Acme/child';

    public function testParent(): void
    {
        $theme = Theme::of(self::CHILD);
        self::assertSame(['frontend', 'Acme/child'], [$theme?->area, $theme?->code]);
        self::assertSame([Hyva::DEFAULT_THEME, Hyva::THEME_MODULE], $theme->parentPackages(self::SHOP), 'through Acme/base');
        self::assertSame([], $theme->parentPackages(null), 'Acme/base is not found without the shop');
        self::assertNull(Theme::of(__DIR__ . '/../../fixtures/check/extension'));
    }

    public function testChangedOriginals(): void
    {
        $t = static fn (string $path, string $hash): array => ['templates', "template:frontend/Acme_Pkg::form/$path.phtml",
            ['calls' => [], 'child_html' => [], 'content_hash' => $hash, 'context_variables' => [], 'view_models' => [], 'wire' => []]];
        $new = TemplatesExtractor::contentHash("<div>the new original</div>\n");
        $from = S::make('1.0.0', [$t('changed', str_repeat('0', 16)), $t('same', str_repeat('1', 16)), $t('current', str_repeat('2', 16)), $t('gone', str_repeat('3', 16))]);
        $to = S::make('2.0.0', [$t('changed', str_repeat('a', 16)), $t('same', str_repeat('1', 16)), $t('current', $new)]);
        $raws = (new TemplateUsages())->extract(ExtensionTree::context(self::CHILD));
        $r = (new Checker())->check(Hyva::DEFAULT_THEME, $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode());
        $f = array_map(static fn ($x): string => "{$x->usage->how} {$x->usage->file} {$x->item['change']} {$x->severity()}", $r['findings']);
        sort($f);
        self::assertSame([
            'template-override Acme_Pkg/templates/form/changed.phtml changed possibly-breaking',
            'template-override Acme_Pkg/templates/form/gone.phtml removed breaking',
        ], $f, 'not: an original that did not change, a copy that is the new original already');

        $moved = S::make('2.0.0', [['templates', 'template:base/Acme_Pkg::form/gone.phtml', $t('gone', str_repeat('4', 16))[2]]]);
        $now = new NewVersion();
        $now->add($moved);
        $r2 = (new Checker())->check(Hyva::DEFAULT_THEME, $raws, $from, $moved, (new Differ(RuleBook::default()))->diff($from, $moved)->encode(), null, $now);
        $gone = array_values(array_filter($r2['findings'], static fn ($x): bool => str_ends_with($x->usage->file, 'gone.phtml')));
        self::assertSame(['possibly-breaking'], array_map(static fn ($x): string => $x->severity(), $gone), 'moved to view/base: the override still applies');

        $overrides = array_filter($raws, static fn ($x): bool => $x->how === 'template-override');
        self::assertCount(6, $overrides);
        $run = (new \ReflectionClass(CheckRun::class))->newInstanceWithoutConstructor();
        $run->raws = $raws;
        $run->parentPackages = [Hyva::DEFAULT_THEME, Hyva::THEME_MODULE];
        $run->fromParent = $r['matched'];
        $names = static fn (string $package): array => array_values(array_map(static fn ($x): string => basename($x->target, '.phtml'), array_filter($run->rawsFor($package), static fn ($x): bool => $x->how === 'template-override')));
        self::assertCount(6, $names(Hyva::DEFAULT_THEME));
        self::assertSame(['module', 'own'], $names('magento/module-checkout'), 'the parent theme has the others');
        $run->parentPackages = [];
        self::assertSame([], $names(Hyva::DEFAULT_THEME), 'not the parent of this theme');
    }
}
