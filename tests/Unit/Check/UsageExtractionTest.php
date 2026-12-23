<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\TemplateUsages;
use CodeSurface\Check\XmlUsages;
use PHPUnit\Framework\TestCase;

final class UsageExtractionTest extends TestCase
{
    private const EXT = __DIR__ . '/../../fixtures/check/extension';

    /** @param list<RawUsage> $u @return list<string> "how target @line" */
    private static function flat(array $u): array
    {
        $out = array_map(static fn (RawUsage $x): string => "{$x->how} {$x->target} {$x->usage->value} {$x->file}:{$x->line}", $u);
        sort($out);
        return $out;
    }

    public function testPhpUsages(): void
    {
        $u = (new PhpUsages())->extract(ExtensionTree::context(self::EXT));
        $f = self::flat($u);
        foreach ([
            'extends Acme\\Pkg\\Model\\AbstractService override src/Model/Service.php:9',
            'implements Acme\\Pkg\\Api\\ServiceInterface override src/Model/Service.php:9',
            'new Acme\\Pkg\\Model\\Helper call src/Model/Service.php:17',
            'instance-call Acme\\Pkg\\Model\\Helper::format call src/Model/Service.php:18',
            'instance-call Acme\\Pkg\\Api\\RepoInterface::save call src/Model/Service.php:19',
            'inherited-call Acme\\Pkg\\Model\\AbstractService::validate call src/Model/Service.php:20',
            'const Acme\\Pkg\\Model\\Helper::MODE call src/Model/Service.php:22',
            'static-call Acme\\Pkg\\Model\\Helper::make call src/Model/Service.php:22',
            'config-path acme/general/enabled call src/Model/Service.php:22',
            'type-hint Acme\\Pkg\\Api\\RepoInterface call src/Model/Service.php:11',
            'extends Magewirephp\\Magewire\\Component override src/Magewire/Pay.php:5',
            'magewire-listener Magewirephp\\Magewire\\Component::acme_saved listen src/Magewire/Pay.php:7',
            'magewire-emit Magewirephp\\Magewire\\Component::acme_paid call src/Magewire/Pay.php:11',
            'inherited-call Magewirephp\\Magewire\\Component::dispatchBrowserEvent call src/Magewire/Pay.php:12',
        ] as $expected) {
            self::assertContains($expected, $f);
        }
        self::assertEmpty(array_filter($f, static fn ($x) => str_contains($x, '::own') || str_contains($x, 'Acme\\Ext\\')), 'own classes and methods are not usages');
        $extends = array_values(array_filter($u, static fn ($x) => $x->how === 'extends' && str_contains($x->target, 'AbstractService')))[0];
        self::assertSame(['__construct', 'place', 'own'], $extends->extra['methods']);
    }

    public function testXmlUsages(): void
    {
        $u = (new XmlUsages())->extract(ExtensionTree::context(self::EXT));
        $f = self::flat($u);
        foreach ([
            'preference Acme\\Pkg\\Api\\RepoInterface override src/etc/frontend/di.xml:3',
            'plugin Acme\\Pkg\\Model\\Form override src/etc/frontend/di.xml:5',
            'di-argument Acme\\Pkg\\Model\\Form/modifiers reference src/etc/frontend/di.xml:7',
            'virtual-type Acme\\Pkg\\Model\\Logger reference src/etc/frontend/di.xml:10',
            'observer acme_pkg_saved listen src/etc/frontend/events.xml:3',
            'layout-handle frontend/acme_pkg_index reference src/view/frontend/layout/acme_pkg_index.xml:2',
            'layout-update frontend/acme_pkg_base reference src/view/frontend/layout/acme_pkg_index.xml:3',
            'layout-reference acme.pkg.methods reference src/view/frontend/layout/acme_pkg_index.xml:5',
            'layout-class Acme\\Pkg\\Block\\Method reference src/view/frontend/layout/acme_pkg_index.xml:6',
            'layout-template Acme_Pkg::method/default.phtml render src/view/frontend/layout/acme_pkg_index.xml:6',
            'layout-argument Acme\\Pkg\\ViewModel\\Methods reference src/view/frontend/layout/acme_pkg_index.xml:9',
            'layout-reference acme.pkg.summary reference src/view/frontend/layout/acme_pkg_index.xml:13',
            'layout-reference acme.pkg.sidebar reference src/view/frontend/layout/acme_pkg_index.xml:13',
        ] as $expected) {
            self::assertContains($expected, $f);
        }
        $plugin = array_values(array_filter($u, static fn ($x) => $x->how === 'plugin'))[0];
        self::assertSame(['submit', 'validate'], $plugin->extra['methods']);
    }

    public function testTemplateUsages(): void
    {
        $f = self::flat((new TemplateUsages())->extract(ExtensionTree::context(self::EXT)));
        foreach ([
            'template-id Acme_Pkg::partial.phtml render src/view/frontend/templates/pay.phtml:1',
            'browser-listen acme-pkg:step-loaded listen src/view/frontend/templates/pay.phtml:2',
            'browser-listen acme:pkg-ready listen src/view/frontend/templates/pay.phtml:4',
            'browser-dispatch acme:pkg-refresh call src/view/frontend/templates/pay.phtml:5',
        ] as $expected) {
            self::assertContains($expected, $f);
        }
    }
}
