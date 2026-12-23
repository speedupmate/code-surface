<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff;

use CodeSurface\Diff\Differ;
use CodeSurface\Diff\DiffItem;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

final class DifferTest extends TestCase
{
    /** @return array<string, DiffItem> */
    private static function items(string $from, string $to): array
    {
        $out = [];
        foreach ((new Differ(RuleBook::default()))->diff($from, $to)->items as $i) {
            $out[$i->key] = $i;
        }
        return $out;
    }

    public function testAddedRemovedChangedAndSets(): void
    {
        $from = S::make('1.0.0', [
            ['php-api', 'class:Acme\\A', S::klass([], 'class', ['Acme\\I1', 'Acme\\I2'])],
            ['php-api', 'class:Acme\\Gone', S::klass()],
            ['di', 'preference:global/Acme\\I1', ['type' => 'Acme\\A']],
        ], ['php' => '>=8.1', 'acme/runtime' => '^1.0']);
        $to = S::make('2.0.0', [
            ['php-api', 'class:Acme\\A', S::klass([], 'class', ['Acme\\I1', 'Acme\\I3'])],
            ['php-api', 'class:Acme\\New', S::klass()],
            ['di', 'preference:global/Acme\\I1', ['type' => 'Acme\\A']],
        ], ['php' => '>=8.2', 'acme/runtime' => '~3.0', 'acme/bridge' => '^1.0']);
        $doc = (new Differ(RuleBook::default()))->diff($from, $to);
        $i = [];
        foreach ($doc->items as $x) {
            $i[$x->key] = $x;
        }
        self::assertSame(['class:Acme\\A', 'class:Acme\\Gone', 'class:Acme\\New'], array_keys($i));
        self::assertSame('removed', $i['class:Acme\\Gone']->change->value);
        self::assertSame('added', $i['class:Acme\\New']->change->value);
        self::assertSame([], $i['class:Acme\\Gone']->related, 'different short names are not related');
        $c = $i['class:Acme\\A']->changes[0];
        self::assertSame('implements', $c->path);
        self::assertSame(['added' => ['Acme\\I3'], 'removed' => ['Acme\\I2']], $c->after->values);
        $req = [];
        foreach ($doc->requires as $r) {
            $req[$r->package] = [$r->change->value, $r->rule];
        }
        self::assertSame(['acme/bridge' => ['added', 'package.require.added'], 'acme/runtime' => ['changed', 'package.require.major-changed'], 'php' => ['changed', 'package.require.changed']], $req);
        self::assertSame(64, strlen($doc->from['snapshot_sha256']));
    }

    public function testParamAlignment(): void
    {
        $m = static fn (array $p) => ['php-api', 'method:Acme\\A::run', S::method($p)];
        $from = S::make('1', [['php-api', 'class:Acme\\A', S::klass()], $m([S::param('a', 'int'), S::param('b', 'string'), S::param('c', 'array')])]);
        $to = S::make('2', [['php-api', 'class:Acme\\A', S::klass()], $m([S::param('x', 'int'), S::param('b', '?string'), S::param('c', 'array'), S::param('d', 'bool', 'false')])]);
        $changes = array_map(static fn ($c) => $c->path, self::items($from, $to)['method:Acme\\A::run']->changes);
        sort($changes);
        self::assertSame(['params[0].name', 'params[1].type', 'params[3]'], $changes);
    }

    public function testInheritedConstructorAndMoveToParent(): void
    {
        $ctor = static fn (array $p) => S::method($p, null);
        $from = S::make('1', [
            ['php-api', 'class:Acme\\Base', S::klass()],
            ['php-api', 'class:Acme\\Child', S::klass(['Acme\\Base'])],
            ['php-api', 'method:Acme\\Base::__construct', $ctor([S::param('form', 'Acme\\Form'), S::param('logger', 'Acme\\Log')]), 'src/Base.php', 5],
            ['php-api', 'method:Acme\\Child::save', S::method()],
        ]);
        $to = S::make('2', [
            ['php-api', 'class:Acme\\Base', S::klass()],
            ['php-api', 'class:Acme\\Child', S::klass(['Acme\\Base'])],
            ['php-api', 'method:Acme\\Base::__construct', $ctor([S::param('form', 'Acme\\Form'), S::param('logger', 'Acme\\Log')]), 'src/Base.php', 5],
            ['php-api', 'method:Acme\\Child::__construct', $ctor([S::param('logger', 'Acme\\Log')]), 'src/Child.php', 7],
            ['php-api', 'method:Acme\\Base::save', S::method()],
        ]);
        $i = self::items($from, $to);
        $ctorItem = $i['method:Acme\\Child::__construct'];
        self::assertSame('changed', $ctorItem->change->value);
        self::assertSame('Acme\\Base', $ctorItem->before['inherited_from']);
        self::assertNull($ctorItem->after['inherited_from']);
        $paths = array_map(static fn ($c) => $c->path, $ctorItem->changes);
        self::assertContains('inherited_from', $paths);
        self::assertContains('params[1]', $paths);
        $save = $i['method:Acme\\Child::save'];
        self::assertSame('changed', $save->change->value);
        self::assertSame('Acme\\Base', $save->after['inherited_from']);
        self::assertSame(['inherited_from'], array_map(static fn ($c) => $c->path, $save->changes));
        self::assertArrayHasKey('method:Acme\\Base::save', $i);
        self::assertSame('added', $i['method:Acme\\Base::save']->change->value);
        self::assertSame(['method:Acme\\Child::save'], $i['method:Acme\\Base::save']->related);
    }

    public function testUnscannedRootIsNotRemoved(): void
    {
        $from = S::make('1', [['js-events', 'api:Magewire.on', ['roles' => ['defined']]], ['js-events', 'api:hyvaCheckout.x', ['roles' => ['defined']]]]);
        $to = S::make('2', [], [], 2, 'acme/demo', ['js-events' => ['api_root_unscanned:Magewire' => 1]]);
        $doc = (new Differ(RuleBook::default()))->diff($from, $to);
        self::assertSame(['js-events api:Magewire.on'], $doc->unscanned);
        self::assertSame(['api:hyvaCheckout.x'], array_map(static fn ($x) => $x->key, $doc->items));
    }

    public function testBundleWithoutDefinitionsCountsAsUnscanned(): void
    {
        $from = S::make('1', [['js-events', 'api:Magewire.emit', ['roles' => ['used']]], ['js-events', 'api:Magewire.plugins', ['roles' => ['defined'], ], 'src/view/t.phtml']]);
        $to = S::make('2', [['js-events', 'api:Magewire.on', ['roles' => ['defined']], 'src/view/base/web/js/magewire.js']]);
        $doc = (new Differ(RuleBook::default(), static fn (string $p): array => ['Magewire' => ['**/web/js/magewire.js', '**/web/js/livewire.js']]))->diff($from, $to);
        self::assertSame(['js-events api:Magewire.on'], $doc->unscanned, 'added only because 1 has no readable bundle');
        self::assertSame(['api:Magewire.emit', 'api:Magewire.plugins'], array_map(static fn ($x) => $x->key, $doc->items));
    }

    /** A Mage-OS snapshot (mage-os/module-quote) compares with the Magento one it replaces; the diff has the magento/* name. */
    public function testMageOsAgainstMagento(): void
    {
        $item = ['php-api', 'class:Magento\\Quote\\Model\\Quote', S::klass()];
        $doc = (new Differ(RuleBook::default()))->diff(S::make('2.4.9', [$item], [], 2, 'magento/module-quote'), S::make('mageos-4.2.0', [], [], 2, 'mage-os/module-quote'));
        self::assertSame('magento/module-quote', $doc->package);
        self::assertSame(['class:Magento\\Quote\\Model\\Quote'], array_map(static fn ($x) => $x->key, $doc->items));
        $this->expectExceptionMessage('Snapshots of different packages');
        (new Differ(RuleBook::default()))->diff(S::make('1', []), S::make('2', [], [], 2, 'mage-os/module-sales'));
    }

    /** Framework parts have no composer.json: their snapshots carry no name, the diff takes the store name. */
    public function testFrameworkPartTakesTheStoreName(): void
    {
        $doc = (new Differ(RuleBook::default()))->diff(S::make('2.4.8-p5', [], [], 2, ''), S::make('2.4.9', [], [], 2, ''), 'magento/framework.app');
        self::assertSame('magento/framework.app', $doc->package);
        self::assertSame('acme/demo', (new Differ(RuleBook::default()))->diff(S::make('1', []), S::make('2', []), 'acme/other')->package, 'a named snapshot keeps its name');
    }

    public function testRefusesOtherGeneration(): void
    {
        $this->expectExceptionMessage('different generations');
        (new Differ(RuleBook::default()))->diff(S::make('1', [], [], 1), S::make('2', [], [], 2));
    }
}
