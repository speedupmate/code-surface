<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Docs;

use CodeSurface\Docs\MarkdownSections;
use CodeSurface\Docs\Slugify;
use CodeSurface\Docs\SpanClassifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DocsIndexTest extends TestCase
{
    public function testSlugs(): void
    {
        self::assertSame('300-2026-10-27', Slugify::slug('[3.0.0] - 2026-10-27'));
        self::assertSame('what-the-acme-module-provides', Slugify::slug('What the acme Module Provides'));
        self::assertSame('hyva-unicode-heading', Slugify::slug('Hyvä Ünïcode Heading'));
        self::assertSame('upgrading-from-acme-1x', Slugify::slug('Upgrading From Acme 1.x'));
        $u = new Slugify();
        self::assertSame(['a', 'a_1', 'a_2'], [$u->unique('A'), $u->unique('A'), $u->unique('A')]);
    }

    public function testEntriesHeadingsAnchorsAndSpans(): void
    {
        $entries = MarkdownSections::parse('upgrading-to-2.0.0.md', (string) file_get_contents(__DIR__ . '/../../fixtures/docs/upgrading-to-2.0.0.md'));
        $byLine = [];
        foreach ($entries as $e) {
            $byLine[$e->line] = $e;
        }
        $form = $byLine[13];
        self::assertSame(['Upgrading to 2.0.0', 'Upgrading From Acme 1.x', 'Backward Incompatible Changes'], $form->heading);
        self::assertSame('backward-incompatible-changes', $form->anchor);
        self::assertSame(['Acme\\Demo\\Form', 'form/view.phtml', 'Acme\\Demo\\Other'], $form->spans);
        self::assertSame(['Form::init(?callable $callback = null)'], $byLine[17]->spans, 'nested bullet is its own entry');
        self::assertSame(['Upgrading to 2.0.0', 'Upgrading From Acme 1.x', 'Backward Incompatible Changes', 'Methods whose signature changed'], $byLine[20]->heading);
        self::assertSame(['Form::edit($id = null)', 'Helper::run(): static'], $byLine[20]->spans);
        self::assertTrue($byLine[23]->isSeeAlso());
        self::assertSame('backward-incompatible-changes_1', $byLine[27]->anchor, 'duplicate heading anchors get _1');
        self::assertSame('changed', $byLine[38]->anchor);
        self::assertSame(['Upgrading to 2.0.0', '[2.0.0] - 2026-10-27', 'Changed'], $byLine[38]->heading);
        foreach ($entries as $e) {
            self::assertNotContains('Ignored\\InCode', $e->spans);
        }
        self::assertSame(16, strlen($form->textSha()));
    }

    /** @return iterable<string, array{string, ?string, ?string}> */
    public static function spans(): iterable
    {
        yield 'fqcn' => ['Acme\\Demo\\Magewire\\Form\\Code', 'fqcn', 'Acme\\Demo\\Magewire\\Form\\Code'];
        yield 'member with args' => ['AbstractThing::init(?callable $callback = null)', 'member', 'AbstractThing'];
        yield 'member with return' => ['WithAttributes::removeThings(string $prefix): static', 'member', 'WithAttributes'];
        yield 'property member' => ['AcmeModifier::$serializer', 'member', 'AcmeModifier'];
        yield 'short class' => ['WithAcmeModifier', 'short-class', 'WithAcmeModifier'];
        yield 'handle' => ['acme_magewire_startup', 'snake', 'acme_magewire_startup'];
        yield 'xml update handle' => ['<update handle="acme_magewire_startup"/>', 'snake', 'acme_magewire_startup'];
        yield 'event placeholder' => ['magewire_<event>', 'snake', 'magewire_*'];
        yield 'template' => ['thing/some-code.phtml', 'template', 'thing/some-code.phtml'];
        yield 'js api' => ['Magewire.emit()', 'js-api', 'Magewire.emit'];
        yield 'browser event' => ['magewire:load', 'js-event', 'magewire:load'];
        yield 'config path' => ['dev/magewire/loader/enable', 'config', 'dev/magewire/loader/enable'];
        yield 'package' => ['magewirephp/magewire', 'package', 'magewirephp/magewire'];
        yield 'directive' => ['wire:model', null, null];
        yield 'directive live' => ['wire:model.live', null, null];
        yield 'alpine' => ['x-init', null, null];
        yield 'version' => ['~3.7.2', null, null];
        yield 'type' => ['array', null, null];
        yield 'words' => ['Stores > Configuration', null, null];
        yield 'method call alone' => ['submit()', null, null];
    }

    #[DataProvider('spans')]
    public function testSpanClassifier(string $raw, ?string $form, ?string $value): void
    {
        $s = SpanClassifier::classify($raw);
        self::assertSame($form, $s?->form);
        self::assertSame($value, $s?->value);
    }
}
