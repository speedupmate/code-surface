<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\Checker;
use CodeSurface\Check\RawUsage;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Diff\Usage as U;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** Changes that cannot break a caller are rated by usage kind; overrides stay breaking. */
final class CallerAwareRatingTest extends TestCase
{
    private const C = 'Acme\\Pkg\\Model\\Msg';

    /** @return array<string, array{0: string, 1: ?string}> "line how key" => [severity, reason] */
    private static function rate(array $fromMethods, array $toMethods, array $raws): array
    {
        $snap = static function (string $v, array $methods): string {
            $items = [
                ['php-api', 'class:' . self::C, S::klass()],
                ['php-api', 'class:Acme\\Pkg\\Model\\Base', S::klass()],
                ['php-api', 'class:Acme\\Pkg\\Model\\Child', S::klass(['Acme\\Pkg\\Model\\Base'])],
            ];
            foreach ($methods as $name => $m) {
                $items[] = ['php-api', 'method:' . self::C . "::$name", $m];
            }
            return S::make($v, $items);
        };
        $from = $snap('1.0.0', $fromMethods);
        $to = $snap('2.0.0', $toMethods);
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode());
        $out = [];
        foreach ($r['findings'] as $f) {
            $out["{$f->usage->line} {$f->usage->how} " . substr($f->item['key'], strlen('method:' . self::C . '::'))] = [$f->severity(), $f->ratedReason];
        }
        ksort($out);
        return $out;
    }

    public function testWideningIsHarmlessForCallersOnly(): void
    {
        $p = static fn (string $name, ?string $type, ?string $default = null) => S::param($name, $type, $default);
        $from = [
            'withMessage' => S::method([$p('message', 'string')], 'self'),
            'nullable' => S::method([$p('a', 'Acme\\Pkg\\Model\\Child')]),
            'parent' => S::method([$p('a', 'Acme\\Pkg\\Model\\Child')]),
            'narrowed' => S::method([$p('a', 'string|int')]),
            'returns' => S::method([], null),
            'optional' => S::method([$p('a', 'int')]),
        ];
        $to = [
            'withMessage' => S::method([$p('message', 'string|Magento\\Framework\\Phrase')], 'self'),
            'nullable' => S::method([$p('a', '?Acme\\Pkg\\Model\\Child')]),
            'parent' => S::method([$p('a', 'Acme\\Pkg\\Model\\Base')]),
            'narrowed' => S::method([$p('a', 'string')]),
            'returns' => S::method([], 'string'),
            'optional' => S::method([$p('a', 'int'), $p('b', 'bool', 'false')]),
        ];
        $raws = [];
        $line = 1;
        foreach (array_keys($from) as $m) {
            $raws[] = new RawUsage('instance-call', self::C . "::$m", U::Call, 'Caller.php', $line++);
        }
        $raws[] = new RawUsage('extends', self::C, U::Override, 'Sub.php', 20, ['methods' => ['withMessage']]);
        $got = self::rate($from, $to, $raws);

        self::assertSame('additive', $got['1 instance-call withMessage'][0], "PayPal's withMessage calls: string widened to string|Phrase");
        self::assertStringContainsString('params[0].type widened string → string|Magento\\Framework\\Phrase', (string) $got['1 instance-call withMessage'][1]);
        self::assertSame(['breaking', null], $got['20 overrides-method withMessage'], 'an override of withMessage is still breaking');
        self::assertSame('additive', $got['2 instance-call nullable'][0], 'nullable added');
        self::assertSame('additive', $got['3 instance-call parent'][0], 'Child widened to its parent Base');
        self::assertSame(['breaking', null], $got['4 instance-call narrowed'], 'string|int to string still breaks callers');
        self::assertSame('additive', $got['5 instance-call returns'][0], 'untyped return narrowed to string');
        self::assertSame(['additive', null], $got['6 instance-call optional'], 'a new optional parameter was already additive for callers');
    }

    public function testDocumentedMagicMembersAreAtMostPossiblyBreaking(): void
    {
        $magic = S::method([], 'void');
        $magic['magic'] = true;
        $raws = [
            new RawUsage('extends', self::C, U::Override, 'Sub.php', 1, ['methods' => ['mount']]),
            new RawUsage('instance-call', self::C . '::getCustomerEmail', U::Call, 'Caller.php', 2),
        ];
        $magicGetter = S::method([], 'string');
        $magicGetter['magic'] = true;
        $got = self::rate(['mount' => $magic, 'getCustomerEmail' => $magicGetter], [], $raws);
        self::assertSame('possibly-breaking', $got['1 overrides-method mount'][0], 'Magewire 1 documented mount() as @method; Magewire 3 does not');
        self::assertNull($got['1 overrides-method mount'][1], 'differ 2 already rates a removed @method possibly-breaking (php-api.method.magic-removed): no lowering, no note');
        self::assertSame('possibly-breaking', $got['2 instance-call getCustomerEmail'][0]);
    }

    public function testLifecycleHookDocumentationIsInformational(): void
    {
        $from = S::make('1.0.0', [
            ['php-api', 'class:Magewirephp\\Magewire\\Component', S::klass()],
            ['php-api', 'method:Magewirephp\\Magewire\\Component::mount', ['magic' => true] + S::method([], 'void')],
        ]);
        $to = S::make('2.0.0', [['php-api', 'class:Magewirephp\\Magewire\\Component', S::klass()]]);
        $raws = [new RawUsage('extends', 'Magewirephp\\Magewire\\Component', U::Override, 'Pay.php', 5, ['methods' => ['mount']])];
        $f = (new Checker())->check('magewirephp/magewire', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode())['findings'];
        $mount = array_values(array_filter($f, static fn ($x) => str_ends_with($x->item['key'], '::mount')))[0];
        self::assertSame('additive', $mount->severity(), 'Magewire 3 still calls mount() by name');
        self::assertStringContainsString('lifecycle hook mount() is called by name', (string) $mount->ratedReason);
    }
}
