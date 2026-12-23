<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\Checker;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** Calls on values returned by package methods resolve through the snapshot return types. */
final class ChainedCallTest extends TestCase
{
    public function testChainsAssignmentsAndInterfaceImplementors(): void
    {
        $ctx = ExtensionTree::context(__DIR__ . '/../../fixtures/check/chain');
        $raws = (new PhpUsages())->extract($ctx);
        $chains = [];
        foreach ($raws as $r) {
            if ($r->how === 'chained-call') {
                $chains[] = "{$r->line} {$r->target} -> " . implode(',', $r->extra['then']);
            }
        }
        self::assertSame([
            '13 Acme\\Pkg\\Model\\ResultFactory::createError -> withMessage',
            '15 Acme\\Pkg\\Model\\FormInterface::getField -> setAttribute',
            '16 Acme\\Pkg\\Model\\FormInterface::getField -> getValue',
            '17 Acme\\Pkg\\Model\\ResultFactory::createError -> withMessage,block',
            '20 Acme\\Pkg\\Model\\ResultFactory::quote -> getShippingAddress,getEmail',
        ], $chains, 'one usage per chain; the root call is reported by its typed receiver');
        self::assertSame(0, $ctx->diagnostics->get('untyped_calls'));

        $m = static fn (?string $ret, array $p = []) => S::method($p, $ret);
        $items = static fn (string $msgType) => [
            ['php-api', 'class:Acme\\Pkg\\Model\\ResultFactory', S::klass()],
            ['php-api', 'method:Acme\\Pkg\\Model\\ResultFactory::createError', $m('Acme\\Pkg\\Model\\Error')],
            ['php-api', 'method:Acme\\Pkg\\Model\\ResultFactory::quote', ['doc_return_type' => 'Acme\\Pkg\\Model\\Error'] + $m(null)],
            ['php-api', 'class:Acme\\Pkg\\Model\\Error', ['traits' => ['Acme\\Pkg\\Model\\Messaging']] + S::klass()],
            ['php-api', 'class:Acme\\Pkg\\Model\\Messaging', S::klass([], 'trait')],
            ['php-api', 'method:Acme\\Pkg\\Model\\Messaging::withMessage', $m('self', [S::param('message', $msgType)])],
            ['php-api', 'method:Acme\\Pkg\\Model\\Messaging::block', $m('static')],
            ['php-api', 'method:Acme\\Pkg\\Model\\Messaging::getShippingAddress', $m('static')],
            ['php-api', 'class:Acme\\Pkg\\Model\\FormInterface', S::klass([], 'interface')],
            ['php-api', 'method:Acme\\Pkg\\Model\\FormInterface::getField', $m('?Acme\\Pkg\\Model\\FieldInterface')],
            ['php-api', 'method:Acme\\Pkg\\Model\\FormInterface::getFields', $m('array')],
            ['php-api', 'class:Acme\\Pkg\\Model\\ElementInterface', S::klass([], 'interface')],
            ['php-api', 'method:Acme\\Pkg\\Model\\ElementInterface::getValue', $m('mixed')],
            ['php-api', 'class:Acme\\Pkg\\Model\\FieldInterface', S::klass(['Acme\\Pkg\\Model\\ElementInterface'], 'interface')],
            ['php-api', 'class:Acme\\Pkg\\Model\\AbstractField', ['traits' => ['Acme\\Pkg\\Model\\WithAttributes']] + S::klass([], 'class', ['Acme\\Pkg\\Model\\FieldInterface'])],
            ['php-api', 'class:Acme\\Pkg\\Model\\TextField', S::klass(['Acme\\Pkg\\Model\\AbstractField'])],
            ['php-api', 'class:Acme\\Pkg\\Model\\WithAttributes', S::klass([], 'trait')],
            ['php-api', 'method:Acme\\Pkg\\Model\\WithAttributes::setAttribute', $m('self', [S::param('name', 'string')])],
        ];
        $from = S::make('1.0.0', $items('string'));
        $to = S::make('2.0.0', $items('string|\\Stringable'));
        $diff = (new Differ(RuleBook::default()))->diff($from, $to)->encode();
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, $diff);
        $keys = [];
        foreach ($r['resolved'] as $u) {
            if ($u->how === 'chained-call') {
                $keys[] = "{$u->line} {$u->key}";
            }
        }
        sort($keys);
        self::assertSame([
            '13 method:Acme\\Pkg\\Model\\Messaging::withMessage',
            '15 method:Acme\\Pkg\\Model\\WithAttributes::setAttribute',
            '16 method:Acme\\Pkg\\Model\\ElementInterface::getValue',
            '17 method:Acme\\Pkg\\Model\\Messaging::block',
            '17 method:Acme\\Pkg\\Model\\Messaging::withMessage',
            '20 method:Acme\\Pkg\\Model\\Messaging::getShippingAddress',
        ], $keys, 'self/static, nullable return, interface inheritance, implementor traits, docblock @return (quote() has no native type)');
        self::assertContains('13 method:Acme\\Pkg\\Model\\Messaging::withMessage', array_map(static fn ($f) => "{$f->usage->line} {$f->item['key']}", $r['findings']));
    }
}
