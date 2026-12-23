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

/** di.xml arguments the package doesn't declare fall back to the constructor; generated classes map to their class. */
final class StructuralFallbackTest extends TestCase
{
    public function testConstructorParameterAndGeneratedClasses(): void
    {
        $items = static fn (array $params) => [
            ['php-api', 'class:Acme\\Pkg\\Model\\Provider', S::klass(['Acme\\Pkg\\Model\\Base'])],
            ['php-api', 'class:Acme\\Pkg\\Model\\Base', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\Base::__construct', S::method($params, null)],
        ];
        $from = S::make('1.0.0', $items([S::param('list', 'array')]));
        $to = S::make('2.0.0', $items([S::param('list', 'array'), S::param('logger', 'Psr\\Log\\LoggerInterface')]));
        $diff = (new Differ(RuleBook::default()))->diff($from, $to)->encode();
        $raws = [
            new RawUsage('di-argument', 'Acme\\Pkg\\Model\\Provider/list', U::Reference, 'etc/di.xml', 5, ['area' => 'frontend']),
            new RawUsage('di-argument', 'Acme\\Pkg\\Model\\Provider/missing', U::Reference, 'etc/di.xml', 6, ['area' => 'frontend']),
            new RawUsage('type-hint', 'Acme\\Pkg\\Model\\ProviderFactory', U::Call, 'A.php', 7),
            new RawUsage('instance-call', 'Acme\\Pkg\\Model\\ProviderFactory::create', U::Call, 'A.php', 8),
            new RawUsage('type-hint', 'Acme\\Pkg\\Model\\Provider\\Proxy', U::Call, 'A.php', 9),
        ];
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, $diff);
        $got = array_map(static fn ($u) => "{$u->line} {$u->how} {$u->key}", $r['resolved']);
        sort($got);
        self::assertSame([
            '5 di-argument method:Acme\\Pkg\\Model\\Base::__construct',
            '7 type-hint class:Acme\\Pkg\\Model\\Provider',
            '8 instance-call class:Acme\\Pkg\\Model\\Provider',
            '8 instance-call method:Acme\\Pkg\\Model\\Base::__construct',
            '9 type-hint class:Acme\\Pkg\\Model\\Provider',
        ], $got, 'an unknown parameter name does not match');
        self::assertSame([0 => true, 2 => true, 3 => true, 4 => true], $r['matched']);
        self::assertContains('5 method:Acme\\Pkg\\Model\\Base::__construct', array_map(static fn ($f) => "{$f->usage->line} {$f->item['key']}", $r['findings']), 'the constructor change reaches the di.xml argument');
    }
}
