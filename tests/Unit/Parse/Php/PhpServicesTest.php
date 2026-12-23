<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Parse\Php;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Php\CanonicalPrinter;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Parse\Php\DocblockMarkers;
use CodeSurface\Parse\Php\PhpParseService;
use CodeSurface\Tests\Support\GoldenTestCase;
use PhpParser\Node\Stmt\ClassMethod;
use PHPUnit\Framework\TestCase;

final class PhpServicesTest extends TestCase
{
    private ExtractionContext $ctx;

    protected function setUp(): void
    {
        $tree = GoldenTestCase::tree(__DIR__ . '/../../../fixtures/parse-php/package');
        $this->ctx = new ExtractionContext($tree, new \ArrayObject(), [], [], new Diagnostics());
    }

    public function testParseErrorIsReturnedNotThrown(): void
    {
        $parsed = $this->ctx->service(PhpParseService::class)->parse('src/Model/Broken.php');
        self::assertFalse($parsed->ok());
        self::assertNotNull($parsed->error);
        self::assertSame($parsed, $this->ctx->service(PhpParseService::class)->parse('src/Model/Broken.php'), 'cached');
    }

    public function testClassIndexAndAncestorsAcrossPackageBoundary(): void
    {
        $index = $this->ctx->service(ClassIndex::class);
        self::assertSame(['Acme\\Parse\\Model\\Base', 'Acme\\Parse\\Model\\Child'], array_keys($index->all()));
        $child = $index->get('acme\\parse\\model\\child');
        self::assertNotNull($child);
        self::assertSame(['Acme\\Parse\\Model\\SomeTrait'], $child->traits);
        $anc = $index->ancestors('Acme\\Parse\\Model\\Child');
        self::assertSame(['Acme\\Parse\\Model\\Base'], array_map(static fn ($c) => $c->fqcn, $anc['chain']));
        self::assertSame('Vendor\\External\\Component', $anc['external']);
        self::assertSame(['Countable'], $index->get('Acme\\Parse\\Model\\Base')?->interfaces);
    }

    public function testPrinterAndMarkers(): void
    {
        $child = $this->ctx->service(ClassIndex::class)->get('Acme\\Parse\\Model\\Child');
        $printer = new CanonicalPrinter();
        /** @var ClassMethod $run */
        $run = $child->node->getMethod('run');
        self::assertSame('Acme\\Parse\\Model\\Helper|null', $printer->type($run->params[0]->type));
        self::assertSame('null', $printer->expr($run->params[0]->default));
        self::assertSame('?Acme\\Parse\\Model\\Helper', $printer->type($run->returnType));
        self::assertSame(['api' => false, 'deprecated' => 'Use H::run() instead'], DocblockMarkers::of($run, $run->attrGroups));

        /** @var ClassMethod $legacy */
        $legacy = $child->node->getMethod('legacy');
        self::assertSame('Countable&Traversable', $printer->type($legacy->params[0]->type));
        self::assertSame("['a' => self::FOO, 'b' => new Acme\\Parse\\Model\\Helper()]", $printer->expr($legacy->params[1]->default));
        self::assertSame('(Countable&Traversable)|null', $printer->type($legacy->returnType));
        self::assertSame(['api' => false, 'deprecated' => 'gone soon'], DocblockMarkers::of($legacy, $legacy->attrGroups));

        self::assertSame(['Vendor\\Attr\\Marker(enabled: false)'], $printer->attributes($child->node->attrGroups));
        $base = $this->ctx->service(ClassIndex::class)->get('Acme\\Parse\\Model\\Base');
        self::assertSame(['api' => true, 'deprecated' => null], DocblockMarkers::of($base->node));
    }
}
