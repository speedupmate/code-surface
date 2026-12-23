<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\MagentoEvents\MagentoEventsExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

final class MagentoEventsExtractorTest extends GoldenTestCase
{
    public function testObserversAndDispatches(): void
    {
        $result = $this->assertGolden(new MagentoEventsExtractor(), 'magento-events/basic');
        $items = self::byKey($result, 'magento-events');
        $d = $result->diagnostics['magento-events'];

        self::assertSame(['instance' => 'Acme\\Events\\Observer\\Log', 'method' => 'execute', 'disabled' => false, 'shared' => true], $items['observer:global/sales_order_place_after/acme_log']->attributes);
        self::assertSame(['instance' => 'Acme\\Events\\Observer\\Off', 'method' => 'run', 'disabled' => true, 'shared' => false], $items['observer:global/sales_order_place_after/acme_off']->attributes);
        self::assertArrayHasKey('observer:frontend/acme_thing_saved/acme_front', $items);

        foreach (['acme_thing_saved', 'acme_thing_promoted', 'acme_thing_assigned', 'acme_thing_*', 'acme_thing_constant', 'acme_thing_param', 'acme_thing_created_manager'] as $e) {
            self::assertSame(['Acme\\Events\\Model\\Thing::save'], $items["dispatch:$e"]->attributes['dispatchers'], $e);
        }
        self::assertArrayNotHasKey('dispatch:browser_only', $items);
        self::assertArrayNotHasKey('dispatch:acme_unresolved', $items);
        self::assertArrayNotHasKey('dispatch:acme_not_a_manager', $items, 'create(X::class) counts only for event manager types');
        foreach (['load_before', 'load_after', 'save_before', 'save_after', 'save_commit_after', 'delete_before', 'delete_after', 'delete_commit_after', 'clear'] as $suffix) {
            self::assertSame(['Acme\\Events\\Model\\Order::$_eventPrefix'], $items["dispatch:acme_order_$suffix"]->attributes['dispatchers'], "model event $suffix");
        }
        self::assertArrayHasKey('dispatch:acme_thing_collection_load_after', $items);
        self::assertArrayNotHasKey('dispatch:acme_thing_collection_save_after', $items, 'collections only dispatch load events');
        self::assertSame(1, $d->get('dynamic_name'));
        self::assertSame(2, $d->get('dispatch_unresolved_receiver'));
    }
}
