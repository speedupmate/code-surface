<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\RangeResolver;
use CodeSurface\Tests\Support\ExamplePack;
use PHPUnit\Framework\TestCase;

final class RangeResolverTest extends TestCase
{
    use ExamplePack;

    private const CO = 'acme/checkout';
    private const MW = 'magewirephp/magewire';

    private static function resolver(): RangeResolver
    {
        $tags = [self::CO => ['1.3.15', '1.3.15.1', '1.3.16', '1.3.17', '1.4.0-beta6', '3.0.0-beta1', '3.0.0', '3.0.0.1', '3.0.2', '3.0.3'], self::MW => ['1.13.3', '1.13.4', '3.7.2', '3.8.0', '3.8.1']];
        $req = [self::CO => ['1.3.16' => '^1.13.3', '1.3.17' => '^1.13.4', '3.0.0' => '~3.7.2', '3.0.2' => '~3.7.2', '3.0.3' => '~3.8.0']];
        return new RangeResolver(static fn (string $p) => $tags[$p] ?? [], static fn (string $p, string $t) => isset($req[$p][$t]) ? [self::MW => $req[$p][$t]] : []);
    }

    public function testNamesTheNewestReleaseAConstraintDoesNotAllow(): void
    {
        $tags = ['hyva-themes/magento2-theme-module' => ['1.3.0', '2.0.0', '3.0.0-beta1'], 'magewirephp/magewire' => ['1.13.4', '3.7.2']];
        $r = new RangeResolver(static fn (string $p): array => $tags[$p] ?? [], static fn (string $p, string $t): array => []);
        self::assertSame(['hyva-themes/magento2-theme-module' => 'composer.json allows hyva-themes/magento2-theme-module ^1.3, not the newest release 2.0.0: name it as the to-version to check against it'],
            $r->notAllowed(['hyva-themes/magento2-theme-module' => '^1.3', 'magewirephp/magewire' => '^1.0 || ^3.0', 'acme/other' => '^1.0']), 'a stable release, of a package the tool checks');
        self::assertSame([], $r->notAllowed(['hyva-themes/magento2-theme-module' => '^1.3'], 'magewirephp/magewire'), 'only the asked package');
        self::assertSame([], $r->notAllowed(['hyva-themes/magento2-theme-module' => 'dev-main']));
    }

    public function testConstraintAcrossMajors(): void
    {
        $r = self::resolver()->resolve([self::CO => '^1.3 || ^3.0', 'hyva-themes/magento2-theme-module' => '^1.3.11']);
        self::assertSame([[self::CO, '1.3.17', '3.0.3'], [self::MW, '1.13.4', '3.8.1']], array_map(static fn ($x) => [$x->package, $x->from, $x->to], $r));
        $r = self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], null, null, '3.0.2');
        self::assertSame([[self::CO, '1.3.17', '3.0.2'], [self::MW, '1.13.4', '3.7.2']], array_map(static fn ($x) => [$x->package, $x->from, $x->to], $r));
        $r = self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], null, '1.3.16', '3.0.2');
        self::assertSame(['1.3.16', '3.0.2'], [$r[0]->from, $r[0]->to]);
    }

    public function testShortVersionsResolveToNewestTagAndSaySo(): void
    {
        $r = self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], null, '1.3', '3.0');
        self::assertSame([[self::CO, '1.3.17', '3.0.3'], [self::MW, '1.13.4', '3.8.1']], array_map(static fn ($x) => [$x->package, $x->from, $x->to], $r));
        self::assertStringContainsString('1.3 resolved to 1.3.17', $r[0]->reason);
        self::assertStringContainsString('3.0 resolved to 3.0.3', $r[0]->reason);
        self::assertSame('3.0.3', self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], null, null, '3')[0]->to);
        $this->expectException(\InvalidArgumentException::class);
        self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], null, '2.0');
    }

    public function testThemeRangePerMinorLineAndFromToOnlyForTheMainPackage(): void
    {
        $tags = [self::CO => ['1.3.17', '3.0.2', '3.0.3'], 'hyva-themes/magento2-theme-module' => ['1.3.10', '1.3.11', '1.3.24', '1.4.12', '1.5.5', '1.5.7']];
        $r = new RangeResolver(static fn (string $p) => $tags[$p] ?? [], static fn () => []);
        $out = $r->resolve([self::CO => '^1.3 || ^3.0', 'hyva-themes/magento2-theme-module' => '^1.3.11'], null, null, '3.0.2');
        self::assertSame([[self::CO, '1.3.17', '3.0.2'], ['hyva-themes/magento2-theme-module', '1.3.24', '1.5.7']], array_map(static fn ($x) => [$x->package, $x->from, $x->to], $out));
        self::assertStringContainsString('newest 1.3.x allowed', $out[1]->reason);
    }

    /** A constraint without a lower bound starts at the installed version, never at the oldest release. */
    public function testNeverFromTheOldestRelease(): void
    {
        $theme = 'hyva-themes/magento2-theme-module';
        $tags = [$theme => ['1.0.0', '1.3.24', '1.5.7'], self::MW => ['1.0.0', '1.13.4', '3.8.1']];
        $resolver = static fn (array $installed = [], array $named = []): RangeResolver => new RangeResolver(static fn (string $p): array => $tags[$p] ?? [], static fn (): array => [], $installed, $named);
        $ranges = static fn (RangeResolver $r, array $requires): array => array_map(static fn ($x): array => [$x->package, $x->from, $x->to], $r->resolve($requires));

        $r = $resolver();
        self::assertSame([], $ranges($r, [$theme => '*', self::MW => '*']));
        self::assertSame([$theme, self::MW], array_keys($r->without));
        self::assertStringContainsString("--range=$theme:<from>..<to>", $r->without[$theme]);
        self::assertSame([[$theme, '1.3.24', '1.5.7']], $ranges($resolver([$theme => '1.3.24']), [$theme => '*']));
        $r = $resolver([$theme => 'v1.5.7']);
        self::assertSame([], $ranges($r, [$theme => '*']), 'the newest one is installed');
        self::assertSame([], $r->without);
        self::assertSame([[$theme, '1.0.0', '1.3.24'], [self::MW, '1.13.4', '3.8.1']], $ranges($resolver([], RangeResolver::parse(["$theme:1.0.0..1.3.24", self::MW . ':1.13..3.8'])), [$theme => '^1.3']), 'named, also when not required');
    }

    public function testPackagesUsedButNotRequired(): void
    {
        $r = self::resolver()->used(self::MW, [new \CodeSurface\Check\Range(self::CO, '1.3.17', '3.0.2', '')]);
        self::assertSame(['1.13.4', '3.7.2'], [$r?->from, $r?->to], 'the versions the checked package needs');
        self::assertNull(self::resolver()->used(self::MW, []), 'nothing says which version');
        $installed = new RangeResolver(static fn (): array => ['1.13.3', '1.13.4', '3.7.2'], static fn (): array => [], [self::MW => '1.13.3']);
        $r = $installed->used(self::MW, []);
        self::assertSame(['1.13.3', '3.7.2', 'used, not required; from: installed; to: newest'], [$r?->from, $r?->to, $r?->reason]);
    }

    public function testNamedRanges(): void
    {
        self::assertSame(['acme/a' => ['1.0', '2.0.1'], 'acme/b' => ['1.0.0-beta1', '3']], RangeResolver::parse(['acme/a:1.0..2.0.1', 'acme/b:1.0.0-beta1..3']));
        foreach (['acme/a', 'acme/a:1.0', 'acme/a:1.0..', 'a:1..2'] as $wrong) {
            try {
                RangeResolver::parse([$wrong]);
                self::fail($wrong);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('<package>:<from>..<to>', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('No range can be given for acme/unknown');
        new RangeResolver(static fn (): array => [], static fn (): array => [], [], ['acme/unknown' => ['1', '2']]);
    }

    public function testEmptyOrInvalidExplicitRangesNameTheVersionsAndTheDefault(): void
    {
        foreach ([
            [['3.0', '3.0'], 'resolved range 3.0.3..3.0.3 is empty'],
            [['3.0.2', '1.3.17'], 'resolved range 3.0.2..1.3.17 is empty'],
            [[null, '9.9.9'], 'to=9.9.9 is not a tag of the clone (newest tag: 3.0.3)'],
            [['2.0', null], 'no stable tag of the clone matches from=2.0'],
        ] as [[$from, $to], $problem]) {
            try {
                self::resolver()->resolve([self::CO => '^1.3 || ^3.0'], self::CO, $from, $to);
                self::fail("$from..$to must be refused");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($problem, $e->getMessage());
                self::assertStringContainsString('Default range from composer.json (^1.3 || ^3.0): 1.3.17..3.0.3', $e->getMessage());
            }
        }
    }

    public function testSingleMajorRangeAndNothingToCheck(): void
    {
        self::assertSame(['1.3.15', '1.3.17'], [self::resolver()->range(self::CO, '^1.3', '1.3.15')->from, self::resolver()->range(self::CO, '^1.3', '1.3.15')->to]);
        self::assertNull(self::resolver()->range(self::CO, '~3.0.3'), 'one allowed version: nothing to diff');
        self::assertSame([], self::resolver()->resolve(['acme/other' => '*']));
    }
}
