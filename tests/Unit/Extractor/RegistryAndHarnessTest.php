<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\ExtractorRegistry;
use CodeSurface\Snapshot\InvalidItem;
use CodeSurface\Tests\Support\DummyExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;
use PHPUnit\Framework\ExpectationFailedException;

final class RegistryAndHarnessTest extends GoldenTestCase
{
    public function testTopologicalOrderWithTiesById(): void
    {
        $r = new ExtractorRegistry([
            new DummyExtractor('magewire', ['php-api', 'layout']),
            new DummyExtractor('templates'),
            new DummyExtractor('layout'),
            new DummyExtractor('php-api'),
            new DummyExtractor('js-events', ['magewire']),
        ]);
        $ids = array_map(static fn ($e) => $e->id(), $r->ordered());
        self::assertSame(['layout', 'php-api', 'magewire', 'js-events', 'templates'], $ids);
        $only = array_map(static fn ($e) => $e->id(), $r->ordered(['js-events']));
        self::assertSame(['layout', 'php-api', 'magewire', 'js-events'], $only);
    }

    public function testCycleIsRejected(): void
    {
        $this->expectExceptionMessage('cycle');
        new ExtractorRegistry([new DummyExtractor('a', ['b']), new DummyExtractor('b', ['a'])]);
    }

    public function testUnknownDependencyIsRejected(): void
    {
        $this->expectExceptionMessage("unknown extractor 'nope'");
        new ExtractorRegistry([new DummyExtractor('a', ['nope'])]);
    }

    public function testUndeclaredDependencyReadThrows(): void
    {
        $this->expectExceptionMessage('without declaring');
        $this->runOn(self::FIXTURES . '/dummy/basic/package', [new DummyExtractor('a', []), new UndeclaredReader()], 'reader');
    }

    public function testGoldenHarnessPassesAndExcludesApply(): void
    {
        $result = $this->assertGolden(new DummyExtractor(), 'dummy/basic');
        $types = array_map(static fn ($i) => $i->attributes['type'], $result->itemsByExtractor['dummy']);
        self::assertSame(['composer.json', 'src/etc/module.xml', 'src/registration.php'], $types);
        self::assertSame(3, $result->diagnostics['dummy']->get('files'));
    }

    public function testGoldenHarnessFailsOnMismatch(): void
    {
        $this->expectException(ExpectationFailedException::class);
        $this->assertGolden(new DummyExtractor('dummy', [], false, 2), 'dummy/basic');
    }

    public function testInvalidItemFailsTheRun(): void
    {
        $this->expectException(InvalidItem::class);
        $this->runOn(self::FIXTURES . '/dummy/basic/package', [new DummyExtractor('dummy', [], true)], 'dummy');
    }
}

final class UndeclaredReader extends DummyExtractor
{
    public function __construct()
    {
        parent::__construct('reader');
    }

    public function extract(\CodeSurface\Package\PackageTree $tree, \CodeSurface\Extractor\ExtractionContext $context): iterable
    {
        $context->items('a');
        return [];
    }
}
