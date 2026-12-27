<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit;

use CodeSurface\Mcp\Tools;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InheritedMethodTest extends TestCase
{
    /** @return iterable<string, array{string, list<array{string, string}>}> */
    public static function words(): iterable
    {
        yield 'from a trait of the parent' => ['child::reset', [['method:Acme\Resets::reset', 'Acme\Child']]];
        yield 'full name' => ['acme\child::run()', [['method:Acme\Base::run', 'Acme\Child']]];
        yield 'declared by the class itself' => ['base::run', []];
        yield 'nowhere' => ['child::gone', []];
        yield 'a class that only ends like it' => ['hild::run', []];
        yield 'not a method' => ['child', []];
        yield 'classes that extend each other' => ['loopa::run', []];
    }

    /** @param list<array{string, string}> $expected */
    #[DataProvider('words')]
    public function testInherited(string $word, array $expected): void
    {
        $class = static fn (string $name, array $a): array => ['kind' => 'php-api', 'key' => "class:Acme\\$name", 'attributes' => $a + ['type' => 'class', 'extends' => [], 'implements' => [], 'traits' => []]];
        $method = static fn (string $name): array => ['kind' => 'php-api', 'key' => "method:Acme\\$name", 'attributes' => []];
        $items = [
            $class('Base', ['traits' => ['Acme\Resets']]), $class('Child', ['extends' => ['Acme\Base']]), $class('Resets', ['type' => 'trait']),
            $class('LoopA', ['extends' => ['Acme\LoopB']]), $class('LoopB', ['extends' => ['Acme\LoopA']]),
            $method('Base::run'), $method('Resets::reset'),
        ];
        $found = (new \ReflectionMethod(Tools::class, 'inherited'))->invoke(null, $items, $word);
        self::assertSame($expected, array_map(static fn (array $f): array => [$f[0]['key'], $f[1]], $found));
    }
}
