<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\CheckReport;
use CodeSurface\Check\Finding;
use CodeSurface\Check\Usage;
use CodeSurface\Diff\Usage as U;
use PHPUnit\Framework\TestCase;

final class CheckReportTest extends TestCase
{
    public function testFindingsSortedAndCounted(): void
    {
        $item = static fn (string $key, string $sev, ?string $verdict) => ['kind' => 'php-api', 'key' => $key, 'change' => 'changed', 'severity' => $sev, 'impacts' => ['call' => 'additive', 'override' => $sev], 'rules' => ['r'], 'docs' => [], 'coverage' => $verdict === null ? null : ['verdict' => $verdict, 'reason' => 'x', 'provider' => null]];
        $r = new CheckReport('acme/ext', 'local-packages/ext', null, 'acme/pkg', '1.0.0', '2.0.0', str_repeat('a', 64));
        $r->findings = [
            new Finding(new Usage('acme/pkg', 'php-api', 'method:A::b', U::Call, 'src/B.php', 3, 'instance-call'), $item('method:A::b', 'breaking', null), 'key'),
            new Finding(new Usage('acme/pkg', 'php-api', 'method:A::c', U::Override, 'src/A.php', 9, 'overrides-method'), $item('method:A::c', 'breaking', 'not-covered'), 'key'),
        ];
        $d = json_decode($r->encode(), true);
        self::assertSame(['src/A.php', 'src/B.php'], array_column(array_column($d['findings'], 'usage'), 'file'), 'breaking first');
        self::assertSame(['additive' => 1, 'breaking' => 1, 'possibly-breaking' => 0], $d['counts']['by_severity'], 'severity is the impact for the usage');
        self::assertSame(1, $d['counts']['by_verdict']['not-covered']);
        $this->expectException(\InvalidArgumentException::class);
        new Usage('p', 'k', 'x', U::Call, 'f', 1, 'guess');
    }

    public function testExtensionFindingsOnlyWhenThereAreSome(): void
    {
        $r = new CheckReport('acme/ext', 'local-packages/ext', null, 'acme/pkg', '1.0.0', '2.0.0', str_repeat('a', 64));
        $none = $r->encode();
        self::assertStringNotContainsString('extension_findings', $none, 'reports without them stay as they were');
        self::assertStringNotContainsString('In the extension itself', (new \CodeSurface\Check\CheckMarkdown())->render((array) json_decode($none, true)));
        $r->extensionFindings = [
            new \CodeSurface\Check\ExtensionFinding('acme.later', 'possibly-breaking', 'src/A.php', 3, 'Second.', null),
            new \CodeSurface\Check\ExtensionFinding('acme.first', 'breaking', 'src/B.php', 7, 'First.', 'Do this.', ['package' => 'acme/pkg']),
        ];
        $r->extensionFindings[0]->coverage = ['verdict' => 'covered', 'provider' => 'acme/compat', 'reason' => 'compat.restored'];
        $json = $r->encode();
        $d = json_decode($json, true);
        self::assertSame(1, $d['format_version']);
        self::assertSame('covered', $d['extension_findings'][1]['coverage']['verdict']);
        self::assertSame(['acme.first', 'acme.later'], array_column($d['extension_findings'], 'rule'), 'breaking first');
        self::assertSame(2, $d['counts']['extension_findings']);
        self::assertSame(0, $d['counts']['findings'], 'the other counts keep their meaning');
        self::assertSame(['details' => ['package' => 'acme/pkg'], 'file' => 'src/B.php', 'fix' => 'Do this.', 'line' => 7, 'message' => 'First.', 'rule' => 'acme.first', 'severity' => 'breaking'], $d['extension_findings'][0]);
        $md = (new \CodeSurface\Check\CheckMarkdown())->render((array) json_decode($json, true));
        self::assertStringContainsString("## In the extension itself (2)\n\n- **breaking** `src/B.php:7` First. Fix: Do this. [acme.first]\n- **possibly-breaking** `src/A.php:3` Second. Covered by `acme/compat`. [acme.later]\n", $md);
    }

    public function testDeprecatedUses(): void
    {
        $r = new CheckReport('acme/ext', 'local-packages/ext', null, 'acme/pkg', '1.0.0', '2.0.0', str_repeat('a', 64));
        self::assertStringNotContainsString('deprecated_uses', $r->encode(), 'reports without them stay as they were');
        $old = new \CodeSurface\Check\DeprecatedUse('js-events', 'api:Acme.save', 'Use store().', false);
        foreach ([9, 4] as $line) {
            $u = new Usage('acme/pkg', 'js-events', 'api:Acme.save', U::Call, 'src/pay.phtml', $line, 'js-api');
            $old->usages[$u->id()] = $u;
        }
        $new = new \CodeSurface\Check\DeprecatedUse('php-api', 'method:A::b', '', true);
        foreach (['instance-call', 'static-call'] as $how) {
            $u = new Usage('acme/pkg', 'php-api', 'method:A::b', U::Call, 'src/B.php', 3, $how);
            $new->usages[$u->id()] = $u;
        }
        $r->deprecatedUses = [$old, $new];
        $json = $r->encode();
        $d = json_decode($json, true);
        self::assertSame(2, $d['counts']['deprecated_uses']);
        self::assertSame(0, $d['counts']['findings'], 'they are no findings');
        self::assertSame([4, 9], array_column($d['deprecated_uses'][0]['places'], 'line'));
        self::assertCount(1, $d['deprecated_uses'][1]['places'], 'one place per line');
        $md = (new \CodeSurface\Check\CheckMarkdown())->render((array) json_decode($json, true));
        self::assertStringContainsString("- `api:Acme.save`: Use store(). — `src/pay.phtml:4`, `src/pay.phtml:9`\n- `method:A::b` (**new in this range**) — `src/B.php:3`\n", $md);
    }

    /** Why structural usages did not resolve, in check.json and check.md. */
    public function testStructuralReasonsInJsonAndMarkdown(): void
    {
        $r = new CheckReport('acme/ext', 'local-packages/ext', null, 'magento/module-quote', '2.4.8', '2.4.9', str_repeat('a', 64));
        $r->unmatched = [
            'actionable' => [
                ['file' => 'src/A.php', 'group' => 'mixed-return', 'how' => 'chained-call', 'line' => 5, 'target' => 'Magento\\Framework\\Event\\Observer::getData', 'reason' => 'mixed-return', 'stopped_at' => 'setData', 'needs' => []],
                ['file' => 'src/B.php', 'group' => 'structural', 'how' => 'chained-call', 'line' => 9, 'target' => 'Magento\\Quote\\Model\\Quote::getPayment', 'reason' => 'package-not-in-run', 'stopped_at' => 'getId', 'needs' => ['Magento\\Framework\\Model\\AbstractModel']],
            ],
            'checked_packages' => ['magento/module-quote'],
            'groups' => ['mixed-return' => 1, 'structural' => 1],
            'reasons' => ['mixed-return' => 1, 'package-not-in-run' => 1],
            'total' => 2,
            'untyped_calls' => 0,
            'untyped_list' => [],
        ];
        $r->addedForChains = [];
        $r->chainExpansion = ['cap_hit' => 'packages', 'max_packages' => 0, 'max_rounds' => 3, 'rounds' => 1, 'unresolved' => ['Magento\\Framework\\Model\\AbstractModel']];
        $d = json_decode($r->encode(), true);
        self::assertSame(['mixed-return' => 1, 'package-not-in-run' => 1], $d['unmatched']['reasons']);
        self::assertSame(['getId', ['Magento\\Framework\\Model\\AbstractModel']], [$d['unmatched']['actionable'][1]['stopped_at'], $d['unmatched']['actionable'][1]['needs']]);
        $md = (new \CodeSurface\Check\CheckMarkdown())->render($d);
        self::assertStringContainsString('Why they did not resolve: `mixed-return` 1, `package-not-in-run` 1.', $md);
        self::assertStringContainsString('src/B.php:9 — package-not-in-run at `getId()` (needs `Magento\\Framework\\Model\\AbstractModel`)', $md);
        self::assertStringContainsString('**packages cap hit**, left unresolved: `Magento\\Framework\\Model\\AbstractModel`', $md);
    }

    /** A diff without a compat layer: the report says why coverage is unknown. */
    public function testCoverageUnresolved(): void
    {
        $r = new CheckReport('acme/ext', 'local-packages/ext', null, 'hyva-themes/magento2-hyva-checkout', '1.3.17', '3.0.3', str_repeat('a', 64));
        $r->coverageUnresolved = 'No magewirephp/magewire version satisfies ~3.8.0 together with acme/compat 1.0.2';
        $d = json_decode($r->encode(), true);
        self::assertSame($r->coverageUnresolved, $d['coverage_unresolved']);
        self::assertStringContainsString('Compat coverage unknown: No magewirephp/magewire version satisfies ~3.8.0', (new \CodeSurface\Check\CheckMarkdown())->render($d));
        $plain = json_decode((new CheckReport('acme/ext', 'p', null, 'x/y', '1', '2', str_repeat('a', 64)))->encode(), true);
        self::assertArrayNotHasKey('coverage_unresolved', $plain);
    }
}
