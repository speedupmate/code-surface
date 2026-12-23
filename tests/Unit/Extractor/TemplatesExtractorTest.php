<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\Templates\TemplatesExtractor;
use CodeSurface\Tests\Support\GoldenTestCase;

final class TemplatesExtractorTest extends GoldenTestCase
{
    public function testContextContract(): void
    {
        $result = $this->assertGolden(new TemplatesExtractor(), 'templates/context');
        $items = self::byKey($result, 'templates');
        $diag = $result->diagnostics['templates'];
        self::assertSame(1, $diag->get('parse_error'));
        self::assertSame(1, $diag->get('dynamic_call'));

        $a = $items['template:frontend/Acme_Templates::form/address.phtml']->attributes;
        self::assertSame(['block', 'escaper', 'magewire', 'this', 'viewModels'], $a['context_variables']);
        self::assertSame(['Acme\\Templates\\ViewModel\\Countries', 'Acme\\Templates\\ViewModel\\Formatter', 'Acme\\Templates\\ViewModel\\Icons'], $a['view_models']);
        foreach (['$block->getChildBlock', '$block->getChildHtml', '$escaper->escapeHtml', '$magewire->isSaving', '$magewire->getId',
            'vm:Acme\\Templates\\ViewModel\\Countries->getList', 'vm:Acme\\Templates\\ViewModel\\Icons->renderHtml',
            'vm:Acme\\Templates\\ViewModel\\Formatter->format', '$viewModels->require', '$this->helper'] as $call) {
            self::assertContains($call, $a['calls']);
        }
        self::assertNotContains('$block->toHtml', $a['calls']);
        self::assertSame(['acme.address.after', 'acme.address.fields'], $a['child_html']);
        self::assertSame(['click=remove', 'key=*', 'loading', 'loading=disabled', 'model=address.country_id', 'model=address.firstname', 'submit=save'], $a['wire']);
        self::assertSame(['model=broken'], $items['template:frontend/Acme_Templates::broken.phtml']->attributes['wire']);
        self::assertArrayHasKey('template:adminhtml/Acme_Templates::config.phtml', $items);
        $file = self::FIXTURES . '/templates/context/package/src/view/adminhtml/templates/config.phtml';
        self::assertSame(TemplatesExtractor::contentHash((string) file_get_contents($file)), $items['template:adminhtml/Acme_Templates::config.phtml']->attributes['content_hash']);

        $golden = (string) file_get_contents(self::FIXTURES . '/templates/context/expected.json');
        foreach (['Secret label', 'Remove', 'Admin text', '<form', 'country_id\']'] as $content) {
            self::assertStringNotContainsString($content, $golden);
        }
    }

    public function testContentHashIgnoresCommentsAndWhitespace(): void
    {
        $h = TemplatesExtractor::contentHash(...);
        $old = "<?php\n/**\n * Copyright 2015\n */\n\$a = 1; // one\n?>\n<div>\n    <b>x</b>\n</div>\n";
        self::assertSame($h($old), $h("<?php\r\n/* Copyright 2025 */\r\n# other\r\n\$a = 1;\r\n?>\r\n<div>\r\n<b>x</b>\r\n</div>"));
        self::assertNotSame($h($old), $h(str_replace('= 1', '= 2', $old)), 'code');
        self::assertNotSame($h($old), $h(str_replace('<b>', '<b class="y">', $old)), 'markup');
        self::assertNotSame($h('<!-- ko if: a -->'), $h('<!-- ko if: b -->'), 'Knockout is in HTML comments');
        self::assertNotSame($h('<a href="http://a"></a>'), $h('<a href="http://b"></a>'), 'not a comment');
    }
}
