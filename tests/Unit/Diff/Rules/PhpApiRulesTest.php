<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Rules\PhpApiRules;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\Attributes\DataProvider;

final class PhpApiRulesTest extends RuleCase
{
    private const C = 'class:Acme\\A';
    private const M = 'method:Acme\\A::run';

    private static function cls(array $over = [], string $type = 'class'): array
    {
        return ['php-api', self::C, array_merge(S::klass([], $type), $over)];
    }

    private static function m(array $over = [], ?array $params = null): array
    {
        return ['php-api', self::M, array_merge(S::method($params ?? [S::param('a', 'int')]), $over)];
    }

    private static function p(array $over): Obj
    {
        return new Obj(array_merge(S::param('a', 'int')->values, $over));
    }

    /** @return iterable<string, array{array, array, string, string, string, ?string}> */
    public static function cases(): iterable
    {
        $c = self::cls();
        $m = self::m();
        yield 'class.added' => [[], [$c], self::C, 'php-api.class.added', 'additive', null];
        yield 'class.removed' => [[$c], [], self::C, 'php-api.class.removed', 'breaking', null];
        yield 'class.replaced-by-alias' => [[$c], [['php-api', 'alias:Acme\\A', ['target' => 'Acme\\B']]], self::C, 'php-api.class.replaced-by-alias', 'possibly-breaking', null];
        yield 'class.type-changed' => [[$c], [self::cls(['type' => 'interface'])], self::C, 'php-api.class.type-changed', 'breaking', null];
        yield 'class.enum-backing-changed' => [[self::cls(['enum_backing' => 'int'])], [self::cls(['enum_backing' => 'string'])], self::C, 'php-api.class.enum-backing-changed', 'breaking', null];
        yield 'class.became-abstract' => [[$c], [self::cls(['abstract' => true])], self::C, 'php-api.class.became-abstract', 'breaking', 'call'];
        yield 'class.became-final' => [[$c], [self::cls(['final' => true])], self::C, 'php-api.class.became-final', 'breaking', 'override'];
        yield 'class.became-readonly' => [[$c], [self::cls(['readonly' => true])], self::C, 'php-api.class.became-readonly', 'additive', 'call'];
        yield 'class.flag-relaxed' => [[self::cls(['final' => true])], [$c], self::C, 'php-api.class.flag-relaxed', 'additive', null];
        yield 'class.parent-changed' => [[$c], [self::cls(['extends' => ['Acme\\P']])], self::C, 'php-api.class.parent-changed', 'breaking', 'override'];
        yield 'class.interface-removed' => [[self::cls(['implements' => ['Acme\\I']])], [$c], self::C, 'php-api.class.interface-removed', 'breaking', 'call'];
        yield 'class.interface-added' => [[$c], [self::cls(['implements' => ['Acme\\I']])], self::C, 'php-api.class.interface-added', 'possibly-breaking', 'override'];
        yield 'class.traits-changed' => [[$c], [self::cls(['traits' => ['Acme\\T']])], self::C, 'php-api.class.traits-changed', 'possibly-breaking', null];
        yield 'class.attributes-changed' => [[$c], [self::cls(['php_attributes' => ['X']])], self::C, 'php-api.class.attributes-changed', 'possibly-breaking', null];
        yield 'class.deprecated' => [[$c], [self::cls(['deprecated' => 'old'])], self::C, 'php-api.class.deprecated', 'possibly-breaking', null];
        yield 'class.api-changed' => [[$c], [self::cls(['api' => true])], self::C, 'php-api.class.api-changed', 'additive', null];
        yield 'interface.method-added' => [[self::cls([], 'interface')], [self::cls([], 'interface'), $m], self::M, 'php-api.interface.method-added', 'breaking', 'override'];
        yield 'method.added' => [[$c], [$c, $m], self::M, 'php-api.method.added', 'additive', null];
        // a method of a class or interface that is itself new (Mage-OS 4.2.0 DistributionMetadataInterface): nothing implements it yet
        yield 'method of a new interface' => [[], [self::cls([], 'interface'), $m], self::M, 'php-api.method.added', 'additive', null];
        yield 'abstract method of a new class' => [[], [$c, self::m(['abstract' => true])], self::M, 'php-api.method.added', 'additive', null];
        yield 'method.abstract-added' => [[$c], [$c, self::m(['abstract' => true])], self::M, 'php-api.method.abstract-added', 'breaking', 'override'];
        yield 'method.removed' => [[$c, $m], [$c], self::M, 'php-api.method.removed', 'breaking', null];
        // a docblock @method (Mage-OS 4.2.0 drops Order::getShippigAddressId): no runtime effect where __call answers it
        yield 'method.magic-removed' => [[$c, self::m(['magic' => true])], [$c], self::M, 'php-api.method.magic-removed', 'possibly-breaking', null];
        yield 'method.magic-changed' => [[$c, self::m(['magic' => true], [])], [$c, self::m(['magic' => true])], self::M, 'php-api.method.magic-changed', 'possibly-breaking', null];
        $ctor = static fn (array $params, array $o = []): array => ['php-api', 'method:Acme\\A::__construct', array_merge(S::method($params), $o)];
        $CT = 'method:Acme\\A::__construct';
        [$a, $b] = [S::param('a', 'int'), S::param('b', 'int', '0')];
        yield 'method.constructor-compatible' => [[$c, $ctor([$a])], [$c, $ctor([$a, $b])], $CT, 'php-api.method.constructor-compatible', 'additive', null];
        yield 'constructor promotion' => [[$c, $ctor([$a])], [$c, $ctor([self::p(['promoted' => 'private'])])], $CT, 'php-api.method.constructor-compatible', 'additive', null];
        yield 'constructor, required parameter' => [[$c, $ctor([$a])], [$c, $ctor([$a, S::param('b', 'int')])], $CT, 'php-api.method.param-added-required', 'breaking', null];
        yield 'abstract constructor' => [[$c, $ctor([$a], ['abstract' => true])], [$c, $ctor([$a, $b], ['abstract' => true])], $CT, 'php-api.method.param-added-optional', 'breaking', 'override'];
        yield 'interface constructor' => [[self::cls([], 'interface'), $ctor([$a])], [self::cls([], 'interface'), $ctor([$a, $b])], $CT, 'php-api.method.param-added-optional', 'breaking', 'override'];
        yield 'method.visibility-narrowed' => [[$c, $m], [$c, self::m(['visibility' => 'protected'])], self::M, 'php-api.method.visibility-narrowed', 'breaking', 'call'];
        yield 'method.visibility-widened' => [[$c, self::m(['visibility' => 'protected'])], [$c, $m], self::M, 'php-api.method.visibility-widened', 'breaking', 'override'];
        yield 'method.static-changed' => [[$c, $m], [$c, self::m(['static' => true])], self::M, 'php-api.method.static-changed', 'breaking', null];
        yield 'method.became-final' => [[$c, $m], [$c, self::m(['final' => true])], self::M, 'php-api.method.became-final', 'breaking', 'override'];
        yield 'method.became-abstract' => [[$c, $m], [$c, self::m(['abstract' => true])], self::M, 'php-api.method.became-abstract', 'breaking', 'call'];
        yield 'method.flag-relaxed' => [[$c, self::m(['final' => true])], [$c, $m], self::M, 'php-api.method.flag-relaxed', 'additive', null];
        yield 'method.return-type-changed' => [[$c, $m], [$c, self::m(['return_type' => 'int'])], self::M, 'php-api.method.return-type-changed', 'possibly-breaking', 'call'];
        yield 'method.param-added-required' => [[$c, $m], [$c, self::m([], [S::param('a', 'int'), S::param('b', 'int')])], self::M, 'php-api.method.param-added-required', 'breaking', 'call'];
        yield 'method.param-added-optional' => [[$c, $m], [$c, self::m([], [S::param('a', 'int'), S::param('b', 'int', '0')])], self::M, 'php-api.method.param-added-optional', 'additive', 'call'];
        yield 'method.param-removed' => [[$c, $m], [$c, self::m([], [])], self::M, 'php-api.method.param-removed', 'breaking', null];
        yield 'method.param-renamed' => [[$c, $m], [$c, self::m([], [S::param('x', 'int')])], self::M, 'php-api.method.param-renamed', 'possibly-breaking', null];
        yield 'method.param-type-changed' => [[$c, $m], [$c, self::m([], [S::param('a', 'string')])], self::M, 'php-api.method.param-type-changed', 'breaking', null];
        yield 'method.param-default-changed' => [[$c, self::m([], [S::param('a', 'int', '1')])], [$c, self::m([], [S::param('a', 'int', '2')])], self::M, 'php-api.method.param-default-changed', 'possibly-breaking', null];
        yield 'method.param-default-removed' => [[$c, self::m([], [S::param('a', 'int', '1')])], [$c, $m], self::M, 'php-api.method.param-default-removed', 'breaking', null];
        yield 'method.param-default-added' => [[$c, $m], [$c, self::m([], [S::param('a', 'int', '1')])], self::M, 'php-api.method.param-default-added', 'breaking', 'override'];
        yield 'method.param-byref-or-variadic-changed' => [[$c, $m], [$c, self::m([], [self::p(['variadic' => true])])], self::M, 'php-api.method.param-byref-or-variadic-changed', 'breaking', null];
        yield 'method.param-promotion-changed' => [[$c, $m], [$c, self::m([], [self::p(['promoted' => 'public'])])], self::M, 'php-api.method.param-promotion-changed', 'breaking', 'override'];
        yield 'method.attributes-changed' => [[$c, $m], [$c, self::m(['php_attributes' => ['X']])], self::M, 'php-api.method.attributes-changed', 'possibly-breaking', null];
        yield 'method.deprecated' => [[$c, $m], [$c, self::m(['deprecated' => ''])], self::M, 'php-api.method.deprecated', 'possibly-breaking', null];
        yield 'member.doc-changed' => [[$c, $m], [$c, self::m(['api' => true])], self::M, 'php-api.member.doc-changed', 'additive', null];
        $base = ['php-api', 'class:Acme\\B', S::klass()];
        $child = self::cls(['extends' => ['Acme\\B']]);
        yield 'member.moved-to-ancestor' => [[$base, $child, $m], [$base, $child, ['php-api', 'method:Acme\\B::run', S::method([S::param('a', 'int')])]], self::M, 'php-api.member.moved-to-ancestor', 'possibly-breaking', 'override'];
        $k = static fn (array $o = []) => ['php-api', 'const:Acme\\A::K', array_merge(['api' => false, 'deprecated' => null, 'final' => false, 'type' => null, 'value' => "'x'", 'visibility' => 'public'], $o)];
        $K = 'const:Acme\\A::K';
        yield 'const.added' => [[$c], [$c, $k()], $K, 'php-api.const.added', 'additive', null];
        yield 'const.removed' => [[$c, $k()], [$c], $K, 'php-api.const.removed', 'breaking', null];
        yield 'const.value-changed' => [[$c, $k()], [$c, $k(['value' => "'y'"])], $K, 'php-api.const.value-changed', 'possibly-breaking', null];
        yield 'const.visibility-narrowed' => [[$c, $k()], [$c, $k(['visibility' => 'protected'])], $K, 'php-api.const.visibility-narrowed', 'breaking', null];
        yield 'const.type-changed' => [[$c, $k()], [$c, $k(['type' => 'string'])], $K, 'php-api.const.type-changed', 'breaking', 'override'];
        yield 'const.became-final' => [[$c, $k()], [$c, $k(['final' => true])], $K, 'php-api.const.became-final', 'breaking', 'override'];
        yield 'const.flag-relaxed' => [[$c, $k(['visibility' => 'protected'])], [$c, $k()], $K, 'php-api.const.flag-relaxed', 'additive', null];
        $case = static fn (string $v) => ['php-api', 'case:Acme\\A::Red', ['value' => $v]];
        yield 'case.added' => [[$c], [$c, $case("'r'")], 'case:Acme\\A::Red', 'php-api.case.added', 'additive', null];
        yield 'case.removed' => [[$c, $case("'r'")], [$c], 'case:Acme\\A::Red', 'php-api.case.removed', 'breaking', null];
        yield 'case.value-changed' => [[$c, $case("'r'")], [$c, $case("'red'")], 'case:Acme\\A::Red', 'php-api.case.value-changed', 'breaking', null];
        $pr = static fn (array $o = []) => ['php-api', 'property:Acme\\A::$x', array_merge(['api' => false, 'default' => null, 'deprecated' => null, 'has_default' => false, 'hooks' => [], 'readonly' => false, 'static' => false, 'type' => 'int', 'visibility' => 'public'], $o)];
        $P = 'property:Acme\\A::$x';
        yield 'property.added' => [[$c], [$c, $pr()], $P, 'php-api.property.added', 'additive', null];
        yield 'property.removed' => [[$c, $pr()], [$c], $P, 'php-api.property.removed', 'breaking', null];
        yield 'property.type-changed' => [[$c, $pr()], [$c, $pr(['type' => 'string'])], $P, 'php-api.property.type-changed', 'breaking', null];
        yield 'property.visibility-narrowed' => [[$c, $pr()], [$c, $pr(['visibility' => 'protected'])], $P, 'php-api.property.visibility-narrowed', 'breaking', null];
        yield 'property.became-readonly' => [[$c, $pr()], [$c, $pr(['readonly' => true])], $P, 'php-api.property.became-readonly', 'breaking', null];
        yield 'property.static-changed' => [[$c, $pr()], [$c, $pr(['static' => true])], $P, 'php-api.property.static-changed', 'breaking', null];
        yield 'property.default-changed' => [[$c, $pr()], [$c, $pr(['default' => '1', 'has_default' => true])], $P, 'php-api.property.default-changed', 'possibly-breaking', null];
        yield 'property.hooks-changed' => [[$c, $pr()], [$c, $pr(['hooks' => ['get']])], $P, 'php-api.property.hooks-changed', 'possibly-breaking', null];
        yield 'property.flag-relaxed' => [[$c, $pr(['visibility' => 'protected'])], [$c, $pr()], $P, 'php-api.property.flag-relaxed', 'additive', null];
        $al = static fn (string $t) => ['php-api', 'alias:Acme\\Old', ['target' => $t]];
        yield 'alias.added' => [[], [$al('Acme\\A')], 'alias:Acme\\Old', 'php-api.alias.added', 'additive', null];
        yield 'alias.removed' => [[$al('Acme\\A')], [], 'alias:Acme\\Old', 'php-api.alias.removed', 'breaking', null];
        yield 'alias.target-changed' => [[$al('Acme\\A')], [$al('Acme\\B')], 'alias:Acme\\Old', 'php-api.alias.target-changed', 'possibly-breaking', null];
    }

    #[DataProvider('cases')]
    public function testRule(array $from, array $to, string $key, string $rule, string $severity, ?string $usage): void
    {
        $this->assertRule($from, $to, $key, $rule, $severity, $usage);
    }

    public function testFunctionsOnlyHaveCallUsage(): void
    {
        $i = self::item([], [['php-api', 'function:Acme\\helper', ['api' => false, 'by_ref_return' => false, 'deprecated' => null, 'params' => [], 'php_attributes' => [], 'return_type' => null]]], 'function:Acme\\helper');
        self::assertSame(['call'], array_keys($i->impacts));
        self::assertSame(['php-api.method.added'], $i->rules);
    }

    public function testEveryRuleHasACase(): void
    {
        self::assertSame([], self::uncovered(PhpApiRules::RULES, self::cases()));
    }
}
