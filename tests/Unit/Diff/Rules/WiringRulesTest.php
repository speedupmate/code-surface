<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff\Rules;

use CodeSurface\Diff\Rules\ConfigRules;
use CodeSurface\Diff\Rules\DiRules;
use CodeSurface\Diff\Rules\MagentoEventsRules;
use CodeSurface\Snapshot\Obj;
use PHPUnit\Framework\Attributes\DataProvider;

/** magento-events, config and di rules. */
final class WiringRulesTest extends RuleCase
{
    /** @return iterable<string, array{array, array, string, string, string, ?string}> */
    public static function cases(): iterable
    {
        $d = static fn (array $x) => ['magento-events', 'dispatch:acme_saved', ['dispatchers' => $x]];
        $o = static fn (array $a = []) => ['magento-events', 'observer:global/acme_saved/acme_log', array_merge(['disabled' => false, 'instance' => 'Acme\\Obs', 'method' => 'execute', 'shared' => true], $a)];
        yield 'me.dispatch.added' => [[], [$d(['A::b'])], 'dispatch:acme_saved', 'magento-events.dispatch.added', 'additive', null];
        yield 'me.dispatch.removed' => [[$d(['A::b'])], [], 'dispatch:acme_saved', 'magento-events.dispatch.removed', 'breaking', 'listen'];
        yield 'me.dispatch.dispatchers-changed' => [[$d(['A::b'])], [$d(['A::b', 'C::d'])], 'dispatch:acme_saved', 'magento-events.dispatch.dispatchers-changed', 'possibly-breaking', 'listen'];
        yield 'me.observer.added' => [[], [$o()], 'observer:global/acme_saved/acme_log', 'magento-events.observer.added', 'additive', null];
        yield 'me.observer.removed' => [[$o()], [], 'observer:global/acme_saved/acme_log', 'magento-events.observer.removed', 'breaking', 'reference'];
        yield 'me.observer.changed' => [[$o()], [$o(['disabled' => true])], 'observer:global/acme_saved/acme_log', 'magento-events.observer.changed', 'possibly-breaking', null];

        $F = 'field:acme/general/enabled';
        $f = static fn (array $a = []) => ['config', 'field:acme/general/enabled', array_merge(['backend_model' => null, 'can_restore' => false, 'config_path' => null, 'depends' => new Obj(), 'frontend_model' => null, 'show_in' => ['default', 'website'], 'source_model' => null, 'type' => 'select', 'validate' => null], $a)];
        $sec = static fn (array $a = []) => ['config', 'section:acme', array_merge(['resource' => 'Acme::c', 'show_in' => ['default'], 'tab' => 'acme'], $a)];
        $def = static fn (?string $v) => ['config', 'default:default/acme/general/enabled', ['value' => $v]];
        yield 'config.node.added' => [[], [$f()], $F, 'config.node.added', 'additive', null];
        yield 'config.node.removed' => [[$f()], [], $F, 'config.node.removed', 'breaking', null];
        yield 'config.field.path-changed' => [[$f()], [$f(['config_path' => 'acme/x'])], $F, 'config.field.path-changed', 'breaking', null];
        yield 'config.field.model-changed' => [[$f()], [$f(['source_model' => 'Acme\\Src'])], $F, 'config.field.model-changed', 'possibly-breaking', null];
        yield 'config.node.scope-narrowed' => [[$f()], [$f(['show_in' => ['default']])], $F, 'config.node.scope-narrowed', 'possibly-breaking', null];
        yield 'config.node.scope-widened' => [[$f()], [$f(['show_in' => ['default', 'store', 'website']])], $F, 'config.node.scope-widened', 'additive', null];
        yield 'config.node.depends-changed' => [[$f()], [$f(['depends' => new Obj(['mode' => '1'])])], $F, 'config.node.depends-changed', 'possibly-breaking', 'reference'];
        yield 'config.node.validate-changed' => [[$f()], [$f(['validate' => 'required-entry'])], $F, 'config.node.validate-changed', 'additive', null];
        yield 'config.node.restore-changed' => [[$f()], [$f(['can_restore' => true])], $F, 'config.node.restore-changed', 'additive', null];
        yield 'config.node.tab-or-resource-changed' => [[$sec()], [$sec(['resource' => 'Acme::d'])], 'section:acme', 'config.node.tab-or-resource-changed', 'possibly-breaking', 'reference'];
        yield 'config.default.added' => [[], [$def('1')], 'default:default/acme/general/enabled', 'config.default.added', 'additive', null];
        yield 'config.default.removed' => [[$def('1')], [], 'default:default/acme/general/enabled', 'config.default.removed', 'possibly-breaking', null];
        yield 'config.default.value-changed' => [[$def('1')], [$def('0')], 'default:default/acme/general/enabled', 'config.default.value-changed', 'possibly-breaking', null];

        $pref = static fn (string $t) => ['di', 'preference:global/Acme\\I', ['type' => $t]];
        $pl = static fn (array $a = []) => ['di', 'plugin:frontend/Acme\\T/acme_p', array_merge(['disabled' => false, 'sort_order' => null, 'type' => 'Acme\\P'], $a)];
        $vt = static fn (array $a = []) => ['di', 'virtual-type:global/AcmeV', array_merge(['shared' => null, 'type' => 'Acme\\B'], $a)];
        $ty = static fn (bool $s) => ['di', 'type:global/Acme\\R', ['shared' => $s]];
        $arg = static fn (?string $v) => ['di', 'argument:global/Acme\\T/limit', ['shared' => null, 'value' => $v, 'xsi_type' => 'number']];
        $PL = 'plugin:frontend/Acme\\T/acme_p';
        yield 'di.preference.added' => [[], [$pref('Acme\\A')], 'preference:global/Acme\\I', 'di.preference.added', 'additive', null];
        yield 'di.preference.removed' => [[$pref('Acme\\A')], [], 'preference:global/Acme\\I', 'di.preference.removed', 'breaking', null];
        yield 'di.preference.type-changed' => [[$pref('Acme\\A')], [$pref('Acme\\B')], 'preference:global/Acme\\I', 'di.preference.type-changed', 'possibly-breaking', null];
        yield 'di.plugin.added' => [[], [$pl()], $PL, 'di.plugin.added', 'possibly-breaking', 'reference'];
        yield 'di.plugin.removed' => [[$pl()], [], $PL, 'di.plugin.removed', 'possibly-breaking', 'reference'];
        yield 'di.plugin.type-changed' => [[$pl()], [$pl(['type' => 'Acme\\Q'])], $PL, 'di.plugin.type-changed', 'possibly-breaking', null];
        yield 'di.plugin.disabled-changed' => [[$pl()], [$pl(['disabled' => true])], $PL, 'di.plugin.disabled-changed', 'possibly-breaking', null];
        yield 'di.plugin.order-changed' => [[$pl()], [$pl(['sort_order' => 10])], $PL, 'di.plugin.order-changed', 'possibly-breaking', null];
        yield 'di.virtual-type.added' => [[], [$vt()], 'virtual-type:global/AcmeV', 'di.virtual-type.added', 'additive', null];
        yield 'di.virtual-type.removed' => [[$vt()], [], 'virtual-type:global/AcmeV', 'di.virtual-type.removed', 'breaking', null];
        yield 'di.virtual-type.type-changed' => [[$vt()], [$vt(['type' => 'Acme\\C'])], 'virtual-type:global/AcmeV', 'di.virtual-type.type-changed', 'possibly-breaking', null];
        yield 'di.type.added' => [[], [$ty(false)], 'type:global/Acme\\R', 'di.type.added', 'additive', null];
        yield 'di.type.shared-changed' => [[$ty(false)], [$ty(true)], 'type:global/Acme\\R', 'di.type.shared-changed', 'possibly-breaking', null];
        yield 'di.argument.added' => [[], [$arg('5')], 'argument:global/Acme\\T/limit', 'di.argument.added', 'additive', null];
        yield 'di.argument.removed' => [[$arg('5')], [], 'argument:global/Acme\\T/limit', 'di.argument.removed', 'possibly-breaking', null];
        yield 'di.argument.changed' => [[$arg('5')], [$arg('6')], 'argument:global/Acme\\T/limit', 'di.argument.changed', 'possibly-breaking', null];
    }

    #[DataProvider('cases')]
    public function testRule(array $from, array $to, string $key, string $rule, string $severity, ?string $usage): void
    {
        $this->assertRule($from, $to, $key, $rule, $severity, $usage);
    }

    public function testEveryRuleHasACase(): void
    {
        self::assertSame([], self::uncovered(MagentoEventsRules::RULES + ConfigRules::RULES + DiRules::RULES, self::cases()));
    }
}
