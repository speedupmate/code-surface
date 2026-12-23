<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Check\Checker;
use CodeSurface\Check\RawUsage;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Diff\Usage as U;
use CodeSurface\Extractor\Routes\RoutesExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;
use CodeSurface\Tests\Support\SnapshotJson as S;

/** routes.xml as kind `routes`; URL routes and routes.xml usages resolve to it. */
final class RoutesExtractorTest extends GoldenTestCase
{
    public function testRoutes(): void
    {
        $items = self::byKey($this->assertGolden(new RoutesExtractor(), 'routes/basic'), 'routes');
        self::assertSame(['id' => 'acme', 'modules' => ['Acme_Routes'], 'router' => 'standard'], $items['route:frontend/acme']->attributes);
        self::assertSame(['Acme_Routes before Magento_Checkout'], $items['route:frontend/checkout']->attributes['modules'], 'a module added to a route by id');
        self::assertSame('admin', $items['route:adminhtml/acme_admin']->attributes['router']);
    }

    public function testRulesAndUsages(): void
    {
        $route = static fn (array $modules, string $id = 'paypal') => ['id' => $id, 'modules' => $modules, 'router' => 'standard'];
        $from = S::make('1.0.0', [['routes', 'route:frontend/paypal', $route(['Magento_Paypal'])], ['routes', 'route:frontend/gone', $route(['Magento_Gone'], 'gone')]]);
        $to = S::make('2.0.0', [['routes', 'route:frontend/paypal', $route(['Magento_Paypal', 'Magento_PaypalExtra before Magento_Paypal'])]]);
        $diff = (new Differ(RuleBook::default()))->diff($from, $to);
        $rules = [];
        foreach ($diff->items as $i) {
            $rules[$i->key] = $i->rules;
        }
        self::assertSame(['routes.route.modules-changed'], $rules['route:frontend/paypal']);
        self::assertSame(['routes.route.removed'], $rules['route:frontend/gone']);

        $raws = [
            new RawUsage('config-path', 'paypal/express/start', U::Call, 'src/Model/Start.php', 5, ['url' => true]),
            new RawUsage('config-path', 'gone/index/x', U::Call, 'src/Model/Gone.php', 6, ['url' => true]),
            new RawUsage('routes-xml', 'frontend/paypal', U::Override, 'src/etc/frontend/routes.xml', 7, ['modules' => ['Acme_Pay']]),
        ];
        $found = [];
        foreach ((new Checker())->check('magento/module-paypal', $raws, $from, $to, $diff->encode())['findings'] as $f) {
            $found[] = "{$f->usage->how} {$f->item['key']} {$f->severity()}";
        }
        sort($found);
        self::assertSame([
            'routes-xml route:frontend/paypal possibly-breaking',
            'url-route route:frontend/gone breaking',
            'url-route route:frontend/paypal additive',
        ], $found, 'a URL to a removed route breaks; module changes matter to extensions that add their module');
    }
}
