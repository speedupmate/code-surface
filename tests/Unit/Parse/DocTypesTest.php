<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Parse;

use CodeSurface\Check\ChainIndex;
use CodeSurface\Parse\Php\DocTypes;
use CodeSurface\Snapshot\StringCap;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** Docblock types over the licence length cap lose no class. */
final class DocTypesTest extends TestCase
{
    public function testLongUnionKeepsEveryClassAndElementType(): void
    {
        $n = static fn (string $c): string => 'Vendor\\Module\\Model\\Something\\Quite\\Long\\' . $c . 'WithAnUncommonlyLongClassName';
        // array<string, A|B>|?C|Coll<E>|F[] with Magento-length names: far over the cap
        $type = 'array<string, \\' . $n('A') . '|\\' . $n('B') . '>|?\\' . $n('C') . '|\\' . $n('Coll') . '<\\' . $n('E') . '>|\\' . $n('F') . '[]';
        self::assertGreaterThan(StringCap::LIMIT, strlen(DocTypes::resolve($type, 'X', [])));

        $capped = DocTypes::resolveCapped($type, 'X', []);
        self::assertIsArray($capped, 'too long for one string: a list of parts');
        $expected = [$n('C'), $n('Coll'), "array<{$n('A')}>", "array<{$n('B')}>", "array<{$n('E')}>", "array<{$n('F')}>"];
        sort($expected);
        self::assertSame($expected, $capped, 'every class: union members, nullable, generic class name, and each element type');
        foreach ($capped as $part) {
            self::assertLessThanOrEqual(StringCap::LIMIT, strlen($part));
        }

        // the check side reads the list like a string
        $chain = new ChainIndex();
        $chain->add(S::make('1.0.0', [
            ['php-api', 'class:Acme\\Repo', S::klass()],
            ['php-api', 'method:Acme\\Repo::find', ['doc_return_type' => $capped] + S::method([], null)],
        ]));
        $classes = $chain->returnClasses('method:Acme\\Repo::find');
        sort($classes);
        self::assertSame([$n('C'), $n('Coll')], $classes);
        $elements = $chain->elementClasses('method:Acme\\Repo::find');
        sort($elements);
        self::assertSame([$n('A'), $n('B'), $n('E'), $n('F')], $elements);
    }

    public function testShortTypesStayStringsAndGenericClassesKeepTheirName(): void
    {
        self::assertSame('array<string, N\\A|N\\B>|N\\C', DocTypes::resolveCapped('array<string, A|B>|C', 'N', []));
        self::assertSame(['N\\Coll'], DocTypes::classes(DocTypes::resolve('Coll<E>', 'N', [])), 'Coll<E> is a Coll');
        self::assertSame(['N\\E'], DocTypes::elements(DocTypes::resolve('Coll<E>', 'N', [])));
        self::assertSame([], DocTypes::classes('array<string, N\\A>'), 'array<…> is not a class');
        self::assertSame(['N\\A'], DocTypes::classes(DocTypes::resolve('?A', 'N', [])), 'nullable');
    }
}
