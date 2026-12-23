<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\UnmatchedClassifier;
use CodeSurface\Diff\Usage as U;
use PHPUnit\Framework\TestCase;

/** Unmatched usages get a group; URL routes and untyped calls are told apart. */
final class UnmatchedTest extends TestCase
{
    public function testUrlRoutesAndUntypedCalls(): void
    {
        $ctx = ExtensionTree::context(__DIR__ . '/../../fixtures/check/unmatched');
        $raws = (new PhpUsages())->extract($ctx);
        $paths = [];
        foreach ($raws as $r) {
            if ($r->how === 'config-path') {
                $paths[$r->target] = !empty($r->extra['url']);
            }
        }
        ksort($paths);
        self::assertSame(['acme/route/redirect' => true, 'acme/route/start' => true, 'acme/settings/enabled' => false, 'checkout/onepage/success' => true], $paths);
        self::assertSame(1, $ctx->diagnostics->get('untyped_calls'), 'only $local->run(): the others are typed through chains');
        self::assertCount(2, array_filter($raws, static fn ($r) => $r->how === 'chained-call'));
    }

    public function testGroups(): void
    {
        $r = static fn (string $how, string $target, array $extra = []): RawUsage => new RawUsage($how, $target, U::Call, 'f.php', 1, $extra);
        $all = [$r('browser-dispatch', 'acme:ready'), $r('browser-listen', 'acme:ready'), $r('magewire-emit', 'X::e', ['event' => 'acme-saved']), $r('magewire-listener', 'Y::e', ['event' => 'acme-saved'])];
        $c = new UnmatchedClassifier(['Acme\\Ext\\'], ['Acme_Ext'], ['acme\\pkg\\model\\form' => true], ['Acme\\Pkg\\'], $all);
        $cases = [
            'php' => $r('type-hint', 'Exception'),
            'own' => $r('type-hint', 'Acme\\Ext\\Model\\CardFactory'),
            'magento-core' => $r('instance-call', 'Magento\\Quote\\Model\\Quote::getPayment'),
            'structural' => $r('di-argument', 'Acme\\Pkg\\Model\\Form/list'),
            'vendor:Psr' => $r('type-hint', 'Psr\\Log\\LoggerInterface'),
            'vendor:Hyva\\CompatModuleFallback' => $r('di-type', 'Hyva\\CompatModuleFallback\\Model\\Registry'),
            'js-library' => $r('browser-listen', 'alpine:init'),
            'route' => $r('config-path', 'checkout/onepage/success', ['url' => true]),
            'name:config-path' => $r('config-path', 'acme/settings/enabled'),
            'name:event' => $r('observer', 'sales_order_place_after'),
            'name:browser-event' => $r('browser-listen', 'other:event'),
        ];
        foreach ($cases as $group => $raw) {
            self::assertSame($group, $c->group($raw), "{$raw->how} {$raw->target}");
        }
        self::assertSame('own', $c->group($all[0]), 'an event the extension both dispatches and listens to is its own');
        self::assertSame('own', $c->group($all[2]));
        self::assertSame('own', $c->group($r('layout-template', 'Acme_Ext::x.phtml')));
        self::assertSame('magento-core', $c->group($r('layout-template', 'Magento_Checkout::x.phtml')));
        self::assertSame('vendor:Hyva_Theme', $c->group($r('layout-template', 'Hyva_Theme::x.phtml')));
    }
}
