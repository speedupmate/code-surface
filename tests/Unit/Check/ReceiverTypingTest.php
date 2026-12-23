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

/** Receivers typed from catch, own methods, foreach, closures, callbacks, after-plugins, ObjectManager, ternaries; untyped calls listed. */
final class ReceiverTypingTest extends TestCase
{
    public function testEachRule(): void
    {
        $ctx = ExtensionTree::context(__DIR__ . '/../../fixtures/check/receivers');
        $usages = new PhpUsages();
        $raws = $usages->extract($ctx);
        $calls = [];
        foreach ($raws as $r) {
            if (in_array($r->how, ['instance-call', 'chained-call'], true)) {
                $calls[] = "{$r->line} {$r->how} {$r->target}" . (isset($r->extra['then']) ? ' -> ' . implode(',', $r->extra['then']) : '');
            }
        }
        sort($calls);
        foreach ([
            '18 instance-call Acme\\Pkg\\Exception\\FooException::getMessage' => 'catch: every class of the union',
            '18 instance-call Acme\\Pkg\\Exception\\BarException::getMessage' => 'catch: every class of the union',
            '21 instance-call Acme\\Pkg\\Model\\Payment::getAdditionalInformation' => 'assigned from an own method (nullable native return)',
            '22 instance-call Acme\\Pkg\\Model\\Checkout::canSkipOrderReviewStep' => 'chain starting at $this->ownMethod() (@return)',
            '24 chained-call Acme\\Pkg\\Model\\FormInterface::getFields -> [],getName' => 'foreach over a package method: element type from the snapshot',
            '27 instance-call Acme\\Pkg\\Model\\Item::getSku' => 'foreach over an own method returning Item[]',
            '31 instance-call Acme\\Pkg\\Model\\Item::getPrice' => 'inline @var',
            '32 instance-call Acme\\Pkg\\Model\\Item::getQty' => 'typed arrow-function parameter',
            '33 instance-call Acme\\Pkg\\Model\\FormInterface::getId' => 'typed closure parameter',
            '34 instance-call Acme\\Pkg\\Model\\Config::getValue' => 'ObjectManager::getInstance()->get(X::class)',
            '36 instance-call Acme\\Pkg\\Model\\Item::getSku' => 'ternary with one null branch',
            '40 instance-call Acme\\Pkg\\Model\\Item::getQty' => 'ternary with the same type on both branches',
            '48 chained-call Acme\\Pkg\\Model\\FormInterface::getFields -> [],getName' => 'array_map callback: elements of a variable holding a package result',
            '50 chained-call Acme\\Pkg\\Model\\FormInterface::getFields -> [],isRequired' => 'array_filter callback over `$list ?? []`',
            '52 instance-call Acme\\Pkg\\Model\\Item::getSku' => 'usort: first parameter',
            '52 instance-call Acme\\Pkg\\Model\\Item::getQty' => 'usort: second parameter',
            '53 instance-call Acme\\Pkg\\Model\\Item::getPrice' => 'array_reduce: the second parameter is the element',
            '57 chained-call Acme\\Pkg\\Model\\FormInterface::getField -> getValue' => 'ternary with a null branch follows the chain in the other',
            '62 chained-call Acme\\Pkg\\Model\\MethodList::getList -> [],getCode' => 'after-plugin $result is the intercepted method\'s return',
        ] as $expected => $rule) {
            self::assertContains($expected, $calls, $rule);
        }
        self::assertSame(9, $ctx->diagnostics->get('untyped_calls'), 'Receivers.php 4, Narrowing.php 5');
        self::assertSame([
            ['file' => 'src/Model/Receivers.php', 'line' => 38, 'method' => 'run', 'receiver' => 'variable'],
            ['file' => 'src/Model/Receivers.php', 'line' => 42, 'method' => 'getQty', 'receiver' => 'variable'],
            ['file' => 'src/Model/Receivers.php', 'line' => 54, 'method' => 'isKey', 'receiver' => 'variable'],
            ['file' => 'src/Model/Receivers.php', 'line' => 55, 'method' => 'cmp', 'receiver' => 'variable'],
        ], array_values(array_filter($usages->untyped, static fn (array $u): bool => $u['file'] === 'src/Model/Receivers.php')), 'the calls left, with their location (ARRAY_FILTER_USE_KEY and uksort pass keys, not elements)');

        // the foreach chain resolves through the element type the package's docblock declares
        $items = [
            ['php-api', 'class:Acme\\Pkg\\Model\\FormInterface', S::klass([], 'interface')],
            ['php-api', 'method:Acme\\Pkg\\Model\\FormInterface::getFields', ['doc_return_type' => 'array<string, Acme\\Pkg\\Model\\FieldInterface>'] + S::method([], 'array')],
            ['php-api', 'class:Acme\\Pkg\\Model\\FieldInterface', S::klass([], 'interface')],
        ];
        $from = S::make('1.0.0', [...$items, ['php-api', 'method:Acme\\Pkg\\Model\\FieldInterface::getName', S::method([], 'string')]]);
        $to = S::make('2.0.0', $items);
        $r = (new Checker())->check('acme/pkg', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode());
        self::assertContains('24 method:Acme\\Pkg\\Model\\FieldInterface::getName', array_map(static fn ($f) => "{$f->usage->line} {$f->item['key']}", $r['findings']), 'removed method found through the foreach element');
    }

    /** `instanceof` narrows a variable in its block, the `&&` right side, the else of a negation and after an early exit; never outside. */
    public function testInstanceofNarrowing(): void
    {
        $ctx = ExtensionTree::context(__DIR__ . '/../../fixtures/check/receivers');
        $usages = new PhpUsages();
        $calls = [];
        foreach ($usages->extract($ctx) as $r) {
            if (in_array($r->how, ['instance-call', 'chained-call'], true) && $r->file === 'src/Model/Narrowing.php') {
                $calls[] = "{$r->line} {$r->target}" . (isset($r->extra['then']) ? ' -> ' . implode(',', $r->extra['then']) : '');
            }
        }
        self::assertSame([
            '13 Acme\\Pkg\\Model\\Item::getSku',
            '20 Acme\\Pkg\\Model\\Item::getQty',
            '28 Acme\\Pkg\\Model\\Payment::getMethod',
            '37 Acme\\Pkg\\Model\\Item::getPrice',
            '55 Acme\\Pkg\\Model\\Item::getName',
            '70 Acme\\Pkg\\Model\\FormInterface::getField',
            '71 Acme\\Pkg\\Model\\Item::isVirtual',
            '72 Acme\\Pkg\\Model\\Item::getStock -> getQty',
            '74 Acme\\Pkg\\Model\\FormInterface::getField -> getValue',
        ], $calls, 'if-block, && right side, early return, early continue in a loop, else of a negated check; a variable holding a package result is narrowed too, and outside the block it is the chain again');
        $untyped = array_map(static fn (array $u): string => "{$u['line']} {$u['method']}", array_values(array_filter($usages->untyped, static fn (array $u): bool => $u['file'] === 'src/Model/Narrowing.php')));
        self::assertSame([
            '15 afterIf',
            '39 outside',
            '46 getSku',
            '53 notNarrowed',
            '63 inClosure',
        ], $untyped, 'no leak: after the if-block, after the loop, after a reassignment, in the negated branch, inside a closure');
    }
}
