<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Parse;

use CodeSurface\Extractor\Diagnostics;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Template\TemplateSegmenter;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Tests\Support\GoldenTestCase;
use PHPUnit\Framework\TestCase;

final class XmlAndTemplateTest extends TestCase
{
    private ExtractionContext $ctx;

    protected function setUp(): void
    {
        $tree = GoldenTestCase::tree(__DIR__ . '/../../fixtures/parse-xml/package');
        $this->ctx = new ExtractionContext($tree, new \ArrayObject(), [], [], new Diagnostics());
    }

    public function testLineNumbersAndAreas(): void
    {
        $xml = $this->ctx->service(XmlService::class);
        $doc = $xml->load('src/etc/frontend/di.xml');
        self::assertTrue($doc->ok());
        $plugin = $doc->dom->getElementsByTagName('plugin')->item(0);
        self::assertSame(4, $plugin->getLineNo());
        self::assertSame('frontend', $xml->area('src/etc/frontend/di.xml'));
        self::assertSame('global', $xml->area('src/etc/di.xml'));
        self::assertSame('adminhtml', $xml->area('src/etc/adminhtml/system/inc.xml'));
        self::assertSame('frontend', $xml->area('src/view/frontend/layout/broken.xml'));
        self::assertNull($xml->area('composer.json'));
        self::assertSame(['src/etc/di.xml', 'src/etc/frontend/di.xml'], $xml->moduleFiles('~^etc/(?:[a-z_]+/)?di\.xml$~'));
    }

    public function testMalformedXmlGivesErrorsNotExceptions(): void
    {
        $doc = $this->ctx->service(XmlService::class)->load('src/view/frontend/layout/broken.xml');
        self::assertFalse($doc->ok());
        self::assertNotEmpty($doc->errors);
    }

    public function testExternalEntitiesAreNotLoaded(): void
    {
        $doc = $this->ctx->service(XmlService::class)->load('src/view/frontend/layout/entity.xml');
        if ($doc->ok()) {
            self::assertStringNotContainsString('root:', $doc->dom->textContent);
        } else {
            self::assertNotEmpty($doc->errors);
        }
    }

    public function testTemplateViewKeepsLinesAndHidesPhp(): void
    {
        $view = $this->ctx->service(TemplateSegmenter::class)->view('src/view/frontend/templates/mixed.phtml');
        self::assertStringNotContainsString('$block', $view->html);
        self::assertStringNotContainsString('$x', $view->html);
        $pos = strpos($view->html, '@acme-saved.window');
        self::assertSame(5, $view->lineAt($pos));
        $pos = strpos($view->html, "CustomEvent('acme-__PHP__-done'");
        self::assertNotFalse($pos);
        self::assertSame(9, $view->lineAt($pos));
        self::assertSame(11, $view->lineAt(strpos($view->html, 'hyvaCheckout.acme.run')));
        $scripts = $view->scripts();
        self::assertCount(1, $scripts);
        self::assertSame(8, $view->lineAt($scripts[0]['offset']));
    }
}
