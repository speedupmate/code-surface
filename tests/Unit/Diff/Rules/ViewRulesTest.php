<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Rules\LayoutRules;
use CodeSurface\Diff\Rules\TemplatesRules;
use CodeSurface\Snapshot\Obj;
use PHPUnit\Framework\Attributes\DataProvider;

/** Rules of the view kinds, such as layout and templates. */
final class ViewRulesTest extends RuleCase
{
    private const H = 'handle:frontend/acme_index';
    private const E = 'element:frontend/acme_index/block:acme.form';
    private const T = 'template:frontend/Acme_Demo::form.phtml';

    private static function h(array $o = []): array
    {
        return ['layout', self::H, array_merge(['page_layout' => null, 'updates' => []], $o)];
    }

    private static function e(array $o = []): array
    {
        return ['layout', self::E, array_merge(['actions' => [], 'after' => null, 'arguments' => new Obj(), 'as' => null, 'before' => null, 'cacheable' => null, 'class' => 'Acme\\Block', 'ifconfig' => null, 'parent' => null, 'template' => 'Acme_Demo::form.phtml'], $o)];
    }

    private static function t(array $o = []): array
    {
        return ['templates', self::T, array_merge(['calls' => ['$block->getForm'], 'child_html' => ['a'], 'content_hash' => '0000000000000000', 'context_variables' => ['block'], 'view_models' => [], 'wire' => ['model=x']], $o)];
    }

    private static function arg(string $name, string $value): Obj
    {
        return new Obj([$name => new Obj(['type' => 'object', 'value' => $value])]);
    }

    /** @return iterable<string, array{array, array, string, string, string, ?string}> */
    public static function cases(): iterable
    {
        yield 'handle.added' => [[], [self::h()], self::H, 'layout.handle.added', 'additive', null];
        yield 'handle.removed' => [[self::h()], [], self::H, 'layout.handle.removed', 'breaking', null];
        yield 'handle.updates-changed' => [[self::h()], [self::h(['updates' => ['x']])], self::H, 'layout.handle.updates-changed', 'possibly-breaking', null];
        yield 'handle.page-layout-changed' => [[self::h()], [self::h(['page_layout' => '1column'])], self::H, 'layout.handle.page-layout-changed', 'possibly-breaking', null];
        yield 'element.added' => [[], [self::e()], self::E, 'layout.element.added', 'additive', null];
        yield 'element.removed' => [[self::e()], [], self::E, 'layout.element.removed', 'breaking', null];
        yield 'element.class-changed' => [[self::e()], [self::e(['class' => 'Acme\\Other'])], self::E, 'layout.element.class-changed', 'breaking', null];
        yield 'element.template-changed' => [[self::e()], [self::e(['template' => 'Acme_Demo::v2.phtml'])], self::E, 'layout.element.template-changed', 'breaking', 'render'];
        yield 'element.parent-changed' => [[self::e()], [self::e(['parent' => 'container:main'])], self::E, 'layout.element.parent-changed', 'possibly-breaking', null];
        yield 'element.order-changed' => [[self::e()], [self::e(['before' => '-'])], self::E, 'layout.element.order-changed', 'possibly-breaking', null];
        yield 'element.arguments-changed' => [[self::e()], [self::e(['arguments' => self::arg('title', 'x')])], self::E, 'layout.element.arguments-changed', 'possibly-breaking', null];
        yield 'element.arguments-component-changed' => [[self::e(['arguments' => self::arg('magewire', 'Acme\\A')])], [self::e(['arguments' => self::arg('magewire', 'Acme\\B')])], self::E, 'layout.element.arguments-component-changed', 'breaking', 'reference'];
        yield 'element.flags-changed' => [[self::e()], [self::e(['ifconfig' => 'acme/x'])], self::E, 'layout.element.flags-changed', 'possibly-breaking', null];
        yield 'element.actions-changed' => [[self::e()], [self::e(['actions' => ['setX']])], self::E, 'layout.element.actions-changed', 'possibly-breaking', null];
        $c = static fn (array $o = []) => ['layout', 'element:frontend/acme_index/container:acme.c', array_merge(['after' => null, 'as' => null, 'before' => null, 'html_class' => null, 'html_id' => null, 'html_tag' => null, 'label_present' => false, 'parent' => null], $o)];
        yield 'element.label-changed' => [[$c()], [$c(['label_present' => true])], 'element:frontend/acme_index/container:acme.c', 'layout.element.label-changed', 'additive', null];
        yield 'element.html-changed' => [[$c()], [$c(['html_class' => 'x'])], 'element:frontend/acme_index/container:acme.c', 'layout.element.html-changed', 'possibly-breaking', 'render'];

        yield 'template.added' => [[], [self::t()], self::T, 'templates.template.added', 'additive', null];
        yield 'template.removed' => [[self::t()], [], self::T, 'templates.template.removed', 'breaking', null];
        yield 'template.content-changed' => [[self::t()], [self::t(['content_hash' => '1111111111111111'])], self::T, 'templates.template.content-changed', 'possibly-breaking', 'render'];
        yield 'template.context-added' => [[self::t()], [self::t(['calls' => ['$block->getForm', '$block->getX']])], self::T, 'templates.template.context-added', 'possibly-breaking', 'render'];
        yield 'template.context-removed' => [[self::t()], [self::t(['calls' => []])], self::T, 'templates.template.context-removed', 'additive', null];
        yield 'template.children-added' => [[self::t()], [self::t(['child_html' => ['a', 'b']])], self::T, 'templates.template.children-added', 'additive', null];
        yield 'template.children-removed' => [[self::t()], [self::t(['child_html' => []])], self::T, 'templates.template.children-removed', 'breaking', 'render'];
        yield 'template.wire-added' => [[self::t()], [self::t(['wire' => ['model=x', 'click=save']])], self::T, 'templates.template.wire-added', 'additive', null];
        yield 'template.wire-removed' => [[self::t()], [self::t(['wire' => []])], self::T, 'templates.template.wire-removed', 'breaking', 'render'];
    }

    #[DataProvider('cases')]
    public function testRule(array $from, array $to, string $key, string $rule, string $severity, ?string $usage): void
    {
        $this->assertRule($from, $to, $key, $rule, $severity, $usage);
    }

    public function testEveryRuleHasACase(): void
    {
        self::assertSame([], self::uncovered(LayoutRules::RULES + TemplatesRules::RULES, self::cases()));
    }
}
