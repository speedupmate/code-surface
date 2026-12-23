<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\RawUsage;
use CodeSurface\Check\TemplateUsages;
use CodeSurface\Extractor\Layout\LayoutExtractor;
use CodeSurface\Extractor\MagentoEvents\MagentoEventsExtractor;
use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Extractor\Templates\TemplatesExtractor;
use CodeSurface\Pack\Magewire\MagewireExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

/** `$x->method(...)` has no arguments to read: it must not stop a check or a build, and still uses the method. */
final class FirstClassCallableTest extends GoldenTestCase
{
    private const PACKAGE = self::FIXTURES . '/callables/package';

    public function testCheckCountsTheMethodAsUsed(): void
    {
        $context = ExtensionTree::context(self::PACKAGE);
        $usages = [...(new PhpUsages())->extract($context), ...(new TemplateUsages())->extract($context)];
        $found = array_map(static fn (RawUsage $u): string => "{$u->how} {$u->target}", $usages);
        self::assertContains('instance-call Acme\\Pkg\\Model\\Helper::format', $found);
    }

    public function testExtractors(): void
    {
        $all = [new LayoutExtractor(), new PhpApiExtractor(), new MagentoEventsExtractor(), new MagewireExtractor(), new TemplatesExtractor()];
        foreach ($all as $extractor) {
            $result = $this->runOn(self::PACKAGE, $all, $extractor->id());
            self::assertArrayHasKey($extractor->id(), $result->itemsByExtractor);
        }
        $events = self::byKey($this->runOn(self::PACKAGE, $all, 'magento-events'), 'magento-events');
        self::assertArrayHasKey('dispatch:acme_callables_done', $events);
    }
}
