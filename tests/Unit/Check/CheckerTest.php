<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\Checker;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\TemplateUsages;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\DiffDocument;
use CodeSurface\Diff\DocumentedOnly;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

final class CheckerTest extends TestCase
{
    /** What the to-version marks as deprecated is listed also when nothing about it changed. */
    public function testDeprecatedUses(): void
    {
        $snapshot = static fn (string $version, ?string $method): string => S::make($version, [
            ['php-api', 'class:Acme\\Pkg\\Model\\Helper', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Helper::format', ['deprecated' => $method] + S::method()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Helper::notUsed', ['deprecated' => 'gone soon'] + S::method()],
            ['js-events', 'api:Acme.pay', ['deprecated' => 'Use Acme.start()', 'roles' => ['defined']]],
        ]);
        $raws = [
            new \CodeSurface\Check\RawUsage('instance-call', 'Acme\\Pkg\\Model\\Helper::format', \CodeSurface\Diff\Usage::Call, 'src/A.php', 5),
            new \CodeSurface\Check\RawUsage('js-api', 'Acme.pay', \CodeSurface\Diff\Usage::Call, 'src/pay.phtml', 7),
        ];
        [$from, $to] = [$snapshot('1.0.0', null), $snapshot('2.0.0', 'Use write()')];
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode());
        self::assertSame([['api:Acme.pay', 'Use Acme.start()', false], ['method:Acme\\Pkg\\Model\\Helper::format', 'Use write()', true]],
            array_map(static fn (\CodeSurface\Check\DeprecatedUse $d): array => [$d->key, $d->note, $d->new], $r['deprecated']));
        self::assertSame(['method:Acme\\Pkg\\Model\\Helper::format'], array_map(static fn ($f): string => $f->item['key'], $r['findings']), 'only the new one is a finding');
        $dropped = (new Checker())->check('acme/pkg', $raws, $to, $from, '{"items":[]}')['deprecated'];
        self::assertSame(['api:Acme.pay'], array_map(static fn (\CodeSurface\Check\DeprecatedUse $d): string => $d->key, $dropped), 'the to-version decides');
    }

    public function testFindings(): void
    {
        $m = static fn (array $p = []) => S::method($p);
        $el = ['actions' => [], 'after' => null, 'arguments' => new \CodeSurface\Snapshot\Obj(), 'as' => null, 'before' => null, 'cacheable' => null, 'class' => 'Acme\\Pkg\\Block\\Methods', 'ifconfig' => null, 'parent' => null, 'template' => null];
        $from = S::make('1.0.0', [
            ['php-api', 'class:Acme\\Pkg\\Model\\Base', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Base::validate', $m([S::param('data', 'array')])],
            ['php-api', 'class:Acme\\Pkg\\Model\\AbstractService', S::klass(['Acme\\Pkg\\Model\\Base'])],
            ['php-api', 'method:Acme\\Pkg\\Model\\AbstractService::place', $m([S::param('data', 'array')])],
            ['php-api', 'class:Acme\\Pkg\\Model\\Helper', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Helper::format', $m()],
            ['php-api', 'class:Acme\\Pkg\\Model\\Form', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Form::submit', $m()],
            ['layout', 'element:frontend/acme_pkg_index/block:acme.pkg.methods', $el],
            ['magento-events', 'dispatch:acme_pkg_saved', ['dispatchers' => ['X::y']]],
            ['templates', 'template:frontend/Acme_Pkg::method/default.phtml', ['calls' => [], 'child_html' => [], 'content_hash' => '0000000000000000', 'context_variables' => [], 'view_models' => [], 'wire' => []]],
            ['magewire', 'out:Acme\\Pkg\\Magewire\\Cart@emit:acme_saved', []],
            ['js-events', 'dispatch:acme:pkg-ready', ['mechanisms' => ['dispatchEvent'], 'targets' => ['window']]],
            ['php-api', 'class:Unrelated\\Thing', S::klass()],
        ]);
        $to = S::make('2.0.0', [
            ['php-api', 'class:Acme\\Pkg\\Model\\Base', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Base::validate', $m([S::param('data', 'array'), S::param('strict', 'bool')])],
            ['php-api', 'class:Acme\\Pkg\\Model\\AbstractService', S::klass(['Acme\\Pkg\\Model\\Base'])],
            ['php-api', 'method:Acme\\Pkg\\Model\\AbstractService::place', $m([S::param('data', 'array'), S::param('x', 'int', '0')])],
            ['php-api', 'class:Acme\\Pkg\\Model\\Form', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Form::submit', S::method([], 'bool')],
            ['layout', 'element:frontend/acme_pkg_index/block:acme.pkg.methods', ['class' => 'Acme\\Pkg\\Block\\Other'] + $el],
            ['templates', 'template:frontend/Acme_Pkg::method/default.phtml', ['calls' => [], 'child_html' => [], 'content_hash' => '1111111111111111', 'context_variables' => [], 'view_models' => [], 'wire' => []]],
            ['php-api', 'class:Unrelated\\Thing', S::klass()],
        ]);
        $doc = (new Differ(RuleBook::default()))->diff($from, $to);
        $doc->documentedOnly[] = new DocumentedOnly('docs/x.md', ['X', 'Y'], 'y', 7, ['Helper']);
        $doc->documentedOnly[] = new DocumentedOnly('docs/x.md', ['X', 'Y'], 'y', 9, ['Unrelated']);
        $doc->docs = ['commit' => 'c', 'index_version' => 1, 'diagnostics' => []];
        $ctx = ExtensionTree::context(__DIR__ . '/../../fixtures/check/extension');
        $raws = [...(new PhpUsages())->extract($ctx), ...(new XmlUsages())->extract($ctx), ...(new TemplateUsages())->extract($ctx)];
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, $doc->encode());
        $f = [];
        foreach ($r['findings'] as $x) {
            $f[] = "{$x->usage->how} {$x->item['key']} {$x->severity()} {$x->via} {$x->usage->file}:{$x->usage->line}";
        }
        sort($f);
        foreach ([
            'overrides-method method:Acme\\Pkg\\Model\\AbstractService::place breaking key src/Model/Service.php:9',
            'inherited-call method:Acme\\Pkg\\Model\\Base::validate breaking key src/Model/Service.php:20',
            'instance-call method:Acme\\Pkg\\Model\\Helper::format breaking key src/Model/Service.php:18',
            'new class:Acme\\Pkg\\Model\\Helper breaking key src/Model/Service.php:17',
            'overrides-method method:Acme\\Pkg\\Model\\Form::submit additive key src/etc/frontend/di.xml:5', // an after plugin that returns what it is given
            'layout-reference element:frontend/acme_pkg_index/block:acme.pkg.methods breaking key src/view/frontend/layout/acme_pkg_index.xml:5',
            'observer dispatch:acme_pkg_saved breaking key src/etc/frontend/events.xml:3',
            'layout-template template:frontend/Acme_Pkg::method/default.phtml possibly-breaking key src/view/frontend/layout/acme_pkg_index.xml:6',
            'magewire-listener out:Acme\\Pkg\\Magewire\\Cart@emit:acme_saved breaking key src/Magewire/Pay.php:7',
            'browser-listen dispatch:acme:pkg-ready breaking key src/view/frontend/templates/pay.phtml:4',
        ] as $expected) {
            self::assertContains($expected, $f);
        }
        self::assertGreaterThan(0, $r['unmatched'], 'usages of classes the package does not have');
        self::assertSame([7], array_column($r['notes'], 'line'), 'only notes naming something the extension uses');
    }
}
