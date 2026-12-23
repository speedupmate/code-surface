<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\Checker;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\UnmatchedClassifier;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** A type name in di.xml is a class or a virtual type: both are found where an extension names them. */
final class VirtualTypesTest extends TestCase
{
    public function testReferencesToVirtualTypes(): void
    {
        $vt = static fn (string $key, string $type = 'Acme\\Pkg\\Model\\Kept'): array => ['di', "virtual-type:$key", ['shared' => null, 'type' => $type]];
        $kept = [['php-api', 'class:Acme\\Pkg\\Model\\Kept', S::klass()], $vt('global/pkgKept')];
        $from = S::make('1.0.0', [...$kept, ['php-api', 'class:Acme\\Pkg\\Model\\Gone', S::klass()],
            $vt('global/pkgLogger'), $vt('frontend/pkgMoved'), $vt('frontend/pkgFrontend'), $vt('adminhtml/pkgAdmin')]);
        $to = S::make('2.0.0', [...$kept, $vt('global/pkgMoved')]);
        $raws = (new XmlUsages())->extract(ExtensionTree::context(__DIR__ . '/../../fixtures/check/virtual-types'));
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode());
        $f = [];
        foreach ($r['findings'] as $x) {
            $f[] = "{$x->usage->how} {$x->item['key']} {$x->severity()} {$x->usage->usage->value} {$x->usage->file}:{$x->usage->line}";
        }
        sort($f);
        self::assertSame([
            'di-object class:Acme\\Pkg\\Model\\Gone breaking reference src/etc/frontend/di.xml:10',
            'di-object virtual-type:frontend/pkgFrontend breaking reference src/etc/frontend/di.xml:13',
            'di-object virtual-type:global/pkgLogger breaking reference src/etc/di.xml:11',
            'di-object virtual-type:global/pkgLogger breaking reference src/etc/di.xml:5',
            'di-object virtual-type:global/pkgLogger breaking reference src/etc/frontend/di.xml:9',
            'di-object virtual-type:global/pkgMoved additive reference src/etc/frontend/di.xml:12',
            'di-type virtual-type:global/pkgLogger breaking reference src/etc/frontend/di.xml:3',
            'virtual-type virtual-type:frontend/pkgFrontend breaking override src/etc/frontend/di.xml:18',
            'virtual-type virtual-type:global/pkgLogger breaking reference src/etc/di.xml:10',
        ], $f, 'not: a string, one of another area, one that stays; one that moved to global is not gone');

        $groups = new UnmatchedClassifier(['Acme\\Ext\\'], [], [], [], $raws);
        $own = array_values(array_filter($raws, static fn ($x): bool => $x->target === 'extOwn'));
        self::assertSame(['own'], array_map($groups->group(...), $own));
    }
}
