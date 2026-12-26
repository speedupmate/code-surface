<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Rules\JsEventsRules;
use CodeSurface\Pack\Magewire\MagewireRules;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\Attributes\DataProvider;

/** magewire and js-events rules. */
final class BrowserRulesTest extends RuleCase
{
    private const C = 'component:Acme\\Form';

    private static function c(array $o = []): array
    {
        return ['magewire', self::C, array_merge(['abstract' => false, 'extends' => 'Magewirephp\\Magewire\\Component', 'layout_bindings' => ['frontend/acme/acme.form'], 'lifecycle_hooks' => [], 'loader' => [], 'magewire_major' => 1, 'php_attributes' => [], 'uncallables' => []], $o)];
    }

    private static function p(array $o = []): array
    {
        return ['magewire', 'property:Acme\\Form::$value', array_merge(['declared_in' => 'Acme\\Form', 'default' => null, 'php_attributes' => [], 'type' => 'string'], $o)];
    }

    private static function m(array $o = []): array
    {
        return ['magewire', 'method:Acme\\Form::save', array_merge(['declared_in' => 'Acme\\Form', 'params' => [], 'php_attributes' => [], 'return_type' => 'void'], $o)];
    }

    /** @return iterable<string, array{array, array, string, string, string, ?string}> */
    public static function cases(): iterable
    {
        $C = self::C;
        yield 'component.added' => [[], [self::c()], $C, 'magewire.component.added', 'additive', null];
        yield 'component.removed' => [[self::c()], [], $C, 'magewire.component.removed', 'breaking', null];
        yield 'component.major-changed' => [[self::c()], [self::c(['magewire_major' => 3])], $C, 'magewire.component.major-changed', 'breaking', null];
        yield 'component.bc-opt-out' => [[self::c()], [self::c(['php_attributes' => ['Magewirephp\\Magewire\\Features\\SupportMagewireBackwardsCompatibility\\HandleBackwardsCompatibility(enabled: false)']])], $C, 'magewire.component.bc-opt-out', 'breaking', 'render'];
        yield 'component.attributes-changed' => [[self::c()], [self::c(['php_attributes' => ['Acme\\Marker']])], $C, 'magewire.component.attributes-changed', 'possibly-breaking', null];
        yield 'component.uncallables-added' => [[self::c()], [self::c(['uncallables' => ['save']])], $C, 'magewire.component.uncallables-added', 'breaking', 'call'];
        yield 'component.uncallables-removed' => [[self::c(['uncallables' => ['save']])], [self::c()], $C, 'magewire.component.uncallables-removed', 'additive', null];
        yield 'component.loader-changed' => [[self::c()], [self::c(['loader' => ['save']])], $C, 'magewire.component.loader-changed', 'possibly-breaking', null];
        yield 'component.hooks-changed' => [[self::c()], [self::c(['lifecycle_hooks' => ['mount']])], $C, 'magewire.component.hooks-changed', 'possibly-breaking', null];
        yield 'component.parent-changed' => [[self::c()], [self::c(['extends' => 'Acme\\Base'])], $C, 'magewire.component.parent-changed', 'possibly-breaking', null];
        yield 'component.binding-removed' => [[self::c()], [self::c(['layout_bindings' => []])], $C, 'magewire.component.binding-removed', 'breaking', 'render'];
        yield 'component.binding-added' => [[self::c()], [self::c(['layout_bindings' => ['frontend/acme/acme.form', 'frontend/x/y']])], $C, 'magewire.component.binding-added', 'additive', null];
        $P = 'property:Acme\\Form::$value';
        yield 'property.added' => [[], [self::p()], $P, 'magewire.property.added', 'additive', null];
        yield 'property.removed' => [[self::p()], [], $P, 'magewire.property.removed', 'breaking', 'render'];
        yield 'property.type-changed' => [[self::p()], [self::p(['type' => 'int'])], $P, 'magewire.property.type-changed', 'breaking', null];
        yield 'property.locked' => [[self::p()], [self::p(['php_attributes' => ['Magewirephp\\Magewire\\Attributes\\Locked']])], $P, 'magewire.property.locked', 'breaking', 'render'];
        yield 'property.default-changed' => [[self::p()], [self::p(['default' => "''"])], $P, 'magewire.property.default-changed', 'possibly-breaking', null];
        yield 'property.changed' => [[self::p()], [self::p(['declared_in' => 'Acme\\Base'])], $P, 'magewire.property.changed', 'possibly-breaking', null];
        $M = 'method:Acme\\Form::save';
        yield 'method.added' => [[], [self::m()], $M, 'magewire.method.added', 'additive', null];
        yield 'method.removed' => [[self::m()], [], $M, 'magewire.method.removed', 'breaking', 'call'];
        yield 'method.params-changed' => [[self::m()], [self::m(['params' => [S::param('id', 'int')]])], $M, 'magewire.method.params-changed', 'breaking', 'call'];
        yield 'method.changed' => [[self::m()], [self::m(['return_type' => 'bool'])], $M, 'magewire.method.changed', 'possibly-breaking', null];
        $l = static fn (string $h) => ['magewire', 'listener:Acme\\Form@reset', ['handler' => $h, 'via' => 'property']];
        yield 'listener.added' => [[], [$l('reset')], 'listener:Acme\\Form@reset', 'magewire.listener.added', 'additive', null];
        yield 'listener.removed' => [[$l('reset')], [], 'listener:Acme\\Form@reset', 'magewire.listener.removed', 'breaking', 'listen'];
        yield 'listener.handler-changed' => [[$l('reset')], [$l('clear')], 'listener:Acme\\Form@reset', 'magewire.listener.handler-changed', 'breaking', 'override'];
        $o = ['magewire', 'out:Acme\\Form@emit:saved', []];
        yield 'out.added' => [[], [$o], 'out:Acme\\Form@emit:saved', 'magewire.out.added', 'additive', null];
        yield 'out.removed' => [[$o], [], 'out:Acme\\Form@emit:saved', 'magewire.out.removed', 'breaking', 'listen'];

        $d = static fn (array $t, array $m = ['dispatchEvent']) => ['js-events', 'dispatch:acme:saved', ['mechanisms' => $m, 'targets' => $t]];
        $li = static fn (array $t) => ['js-events', 'listen:acme:saved', ['mechanisms' => ['addEventListener'], 'targets' => $t]];
        $api = static fn (array $r, ?string $deprecated = null) => ['js-events', 'api:Acme.save', ['deprecated' => $deprecated, 'roles' => $r]];
        yield 'dispatch.added' => [[], [$d(['window'])], 'dispatch:acme:saved', 'js-events.dispatch.added', 'additive', null];
        yield 'dispatch.removed' => [[$d(['window'])], [], 'dispatch:acme:saved', 'js-events.dispatch.removed', 'breaking', 'listen'];
        yield 'dispatch.targets-removed' => [[$d(['window'])], [$d(['element'])], 'dispatch:acme:saved', 'js-events.dispatch.targets-removed', 'breaking', 'listen'];
        yield 'dispatch.targets-added' => [[$d(['window'])], [$d(['element', 'window'])], 'dispatch:acme:saved', 'js-events.dispatch.targets-added', 'additive', null];
        yield 'listen.added' => [[], [$li(['window'])], 'listen:acme:saved', 'js-events.listen.added', 'additive', null];
        yield 'listen.removed' => [[$li(['window'])], [], 'listen:acme:saved', 'js-events.listen.removed', 'possibly-breaking', 'call'];
        yield 'listen.targets-changed' => [[$li(['window'])], [$li(['document'])], 'listen:acme:saved', 'js-events.listen.targets-changed', 'possibly-breaking', 'call'];
        yield 'event.mechanisms-changed' => [[$d(['window'])], [$d(['window'], ['custom-event'])], 'dispatch:acme:saved', 'js-events.event.mechanisms-changed', 'additive', null];
        yield 'api.added' => [[], [$api(['defined'])], 'api:Acme.save', 'js-events.api.added', 'additive', null];
        yield 'api.removed' => [[$api(['defined'])], [], 'api:Acme.save', 'js-events.api.removed', 'breaking', 'call'];
        yield 'api.defined-dropped' => [[$api(['defined', 'used'])], [$api(['used'])], 'api:Acme.save', 'js-events.api.removed', 'breaking', 'render'];
        yield 'api.defined-added' => [[$api(['used'])], [$api(['defined', 'used'])], 'api:Acme.save', 'js-events.api.defined-added', 'additive', null];
        yield 'api.deprecated' => [[$api(['defined'])], [$api(['defined'], 'use store()')], 'api:Acme.save', 'js-events.api.deprecated', 'possibly-breaking', 'call'];
        yield 'api.deprecation-dropped' => [[$api(['defined'], 'use store()')], [$api(['defined'])], 'api:Acme.save', 'js-events.api.doc-changed', 'additive', null];
        yield 'api.used-only-changed' => [[$api(['used'])], [], 'api:Acme.save', 'js-events.api.used-only-changed', 'additive', null];
    }

    #[DataProvider('cases')]
    public function testRule(array $from, array $to, string $key, string $rule, string $severity, ?string $usage): void
    {
        $this->assertRule($from, $to, $key, $rule, $severity, $usage);
    }

    public function testEveryRuleHasACase(): void
    {
        self::assertSame([], self::uncovered(MagewireRules::RULES + JsEventsRules::RULES, self::cases()));
    }
}
