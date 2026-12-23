<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ChainIndex;
use CodeSurface\Check\Checker;
use CodeSurface\Check\CheckService;
use CodeSurface\Check\RawUsage;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Diff\Usage as U;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/**
 * Where a chain stops and why, the classes it needs, generated factories and proxies, and
 * inherited members resolved in the package that declares them.
 */
final class ChainExpansionTest extends TestCase
{
    private static function quote(): string
    {
        return S::make('1.0.0', [
            ['php-api', 'class:Magento\\Quote\\Model\\Quote', S::klass(['Magento\\Framework\\Model\\AbstractModel'])],
            ['php-api', 'method:Magento\\Quote\\Model\\Quote::getPayment', S::method([], 'Magento\\Quote\\Model\\Quote\\Payment')],
            ['php-api', 'class:Magento\\Quote\\Model\\Quote\\Payment', S::klass(['Magento\\Framework\\Model\\AbstractModel'])],
            ['php-api', 'method:Magento\\Quote\\Model\\Quote::getItems', ['doc_return_type' => 'array'] + S::method([], null)],
            ['php-api', 'class:Magento\\Quote\\Model\\Session', S::klass()],
            ['php-api', 'method:Magento\\Quote\\Model\\Session::getQuote', S::method([], 'Magento\\Quote\\Model\\Quote')],
            ['php-api', 'class:Magento\\Quote\\Model\\Agreement', S::klass()],
            ['php-api', 'method:Magento\\Quote\\Model\\Agreement::isActive', S::method([], 'bool')],
            ['php-api', 'class:Magento\\Quote\\Api\\CartInterface', S::klass([], 'interface')],
            ['php-api', 'method:Magento\\Quote\\Api\\CartInterface::getId', S::method([], 'int')],
        ], [], 8, 'magento/module-quote');
    }

    private static function model(string $version, string $ret): string
    {
        return S::make($version, [
            ['php-api', 'class:Magento\\Framework\\Model\\AbstractModel', S::klass(['Magento\\Framework\\DataObject'])],
            ['php-api', 'method:Magento\\Framework\\Model\\AbstractModel::getId', S::method([], $ret)],
        ], [], 8, 'magento/framework.model');
    }

    public function testWalkReasonsAndNeeds(): void
    {
        $chain = new ChainIndex();
        $chain->add(self::quote());
        $walk = static fn (string $root, string $first, array $then): ?array => $chain->walk($root, $first, $then)['stop'];

        $stop = $walk('Magento\\Quote\\Model\\Session', 'getQuote', ['getPayment', 'getId']);
        self::assertSame(['package-not-in-run', 'getId', ['Magento\\Framework\\Model\\AbstractModel']], [$stop['reason'], $stop['method'], $stop['needs']]);
        self::assertSame(['Magento\\Framework\\Model\\AbstractModel' => 2], CheckService::chainNeeds([
            new RawUsage('chained-call', 'Magento\\Quote\\Model\\Session::getQuote', U::Call, 'A.php', 1, ['then' => ['getPayment', 'getId']]),
            new RawUsage('instance-call', 'Magento\\Quote\\Model\\Quote::getId', U::Call, 'A.php', 2),
            new RawUsage('instance-call', 'Magento\\Quote\\Model\\Quote::getPayment', U::Call, 'A.php', 3),
            new RawUsage('instance-call', 'Acme\\Other\\Thing::getId', U::Call, 'A.php', 4),
        ], $chain), 'the chain and the inherited call; a declared member and an unknown receiver need nothing');

        $stop = $walk('Magento\\Quote\\Model\\Quote', 'getItems', ['[]', 'getSku']);
        self::assertSame(['mixed-return', 'getSku', ['method:Magento\\Quote\\Model\\Quote::getItems']], [$stop['reason'], $stop['method'], $stop['after']], 'an array without element type');
        self::assertSame('mixed-return', $walk('Magento\\Quote\\Model\\Agreement', 'isActive', ['foo'])['reason'], 'a scalar ends the chain');
        self::assertSame('member-not-found', $walk('Magento\\Quote\\Api\\CartInterface', 'getQuote', ['x'])['reason'], 'every class known, no such method');

        // A generated factory's create() gives its class, an interface factory its interface (no DI
        // preference), a proxy behaves as its class; only when the generated class is in no snapshot
        self::assertNull($walk('Magento\\Quote\\Model\\AgreementFactory', 'create', ['isActive']));
        self::assertSame(['method:Magento\\Quote\\Model\\Agreement::isActive'], $chain->chain('Magento\\Quote\\Model\\AgreementFactory', 'create', ['isActive']));
        self::assertSame(['method:Magento\\Quote\\Api\\CartInterface::getId'], $chain->chain('Magento\\Quote\\Api\\CartInterfaceFactory', 'create', ['getId']));
        self::assertSame(['method:Magento\\Quote\\Model\\Quote::getPayment'], $chain->chain('Magento\\Quote\\Model\\Session\\Proxy', 'getQuote', ['getPayment']));
        self::assertSame('generated-class', $walk('Magento\\Quote\\Model\\AgreementFactory', 'get', ['isActive'])['reason'], 'only create() is known on a factory');

        $real = new ChainIndex();
        $real->add(self::quote());
        $real->add(S::make('1.0.0', [
            ['php-api', 'class:Magento\\Quote\\Model\\AgreementFactory', S::klass()],
            ['php-api', 'method:Magento\\Quote\\Model\\AgreementFactory::create', S::method([], 'Magento\\Quote\\Model\\Session')],
        ], [], 8, 'magento/module-other'));
        self::assertSame(['method:Magento\\Quote\\Model\\Session::getQuote'], $real->chain('Magento\\Quote\\Model\\AgreementFactory', 'create', ['getQuote']), 'a real class of that name wins');
    }

    public function testInheritedMemberResolvesInTheDeclaringPackage(): void
    {
        $quote = self::quote();
        $from = self::model('2.4.8', 'mixed');
        $to = self::model('2.4.9', 'int');
        $chain = new ChainIndex();
        foreach ([$quote, $from, $to] as $json) {
            $chain->add($json);
        }
        $raws = [
            new RawUsage('instance-call', 'Magento\\Quote\\Model\\Quote::getId', U::Call, 'A.php', 2),
            new RawUsage('chained-call', 'Magento\\Quote\\Model\\Session::getQuote', U::Call, 'A.php', 3, ['then' => ['getPayment', 'getId']]),
        ];
        self::assertSame([], CheckService::chainNeeds($raws, $chain), 'AbstractModel is in the run; DataObject is not needed for getId');
        $diff = (new Differ(RuleBook::default()))->diff($from, $to)->encode();
        $r = (new Checker())->check('magento/framework.model', $raws, $from, $to, $diff, $chain);
        self::assertSame(['2 method:Magento\\Framework\\Model\\AbstractModel::getId', '3 method:Magento\\Framework\\Model\\AbstractModel::getId'],
            array_map(static fn ($f) => "{$f->usage->line} {$f->item['key']}", $r['findings']));
        $q = (new Checker())->check('magento/module-quote', $raws, $quote, $quote, '{"items":[]}', $chain);
        self::assertSame(['3 method:Magento\\Quote\\Model\\Quote::getPayment'], array_map(static fn ($u) => "{$u->line} {$u->key}", $q['resolved']), 'module-quote emits only its own keys');
    }

    public function testStructuralReasons(): void
    {
        $chain = new ChainIndex();
        $chain->add(self::quote());
        $reason = static fn (RawUsage $r): array => CheckService::structuralReason($r, $chain, ['magento/module-quote']);
        self::assertSame(['reason' => 'package-not-in-run', 'stopped_at' => 'getId', 'needs' => ['Magento\\Framework\\Model\\AbstractModel']],
            $reason(new RawUsage('chained-call', 'Magento\\Quote\\Model\\Session::getQuote', U::Call, 'A.php', 1, ['then' => ['getId']])));
        self::assertSame('generated-class', $reason(new RawUsage('type-hint', 'Magento\\Quote\\Model\\Thing\\Interceptor', U::Call, 'A.php', 1))['reason']);
        self::assertSame('class-not-found', $reason(new RawUsage('type-hint', 'Magento\\Quote\\Model\\Gone', U::Call, 'A.php', 1))['reason']);
        self::assertSame('package-not-in-run', $reason(new RawUsage('type-hint', 'Magento\\Sales\\Model\\Order', U::Call, 'A.php', 1))['reason']);
    }
}
