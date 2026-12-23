<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Snapshot;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Snapshot\StringCap;
use PHPUnit\Framework\TestCase;

final class CanonicalJsonTest extends TestCase
{
    public function testKeysSortedRecursivelyAndListsSortedExceptOrdered(): void
    {
        $json = CanonicalJson::encodeCompact(new Obj([
            'b' => ['z', 'a', 'm'],
            'a' => new Obj(['y' => 1, 'x' => 2]),
            'params' => ['z', 'a'],
            'steps' => ['shipping', 'payment'],
        ]));
        self::assertSame('{"a":{"x":2,"y":1},"b":["a","m","z"],"params":["z","a"],"steps":["shipping","payment"]}', $json);
    }

    public function testEmptyObjectVersusEmptyList(): void
    {
        self::assertSame('{"attributes":{},"list":[]}', CanonicalJson::encodeCompact(['attributes' => new Obj(), 'list' => []]));
    }

    public function testUnicodeSlashesAndFloats(): void
    {
        self::assertSame('{"f":1.0,"p":"a/b","u":"Hyvä"}', CanonicalJson::encodeCompact(['u' => 'Hyvä', 'p' => 'a/b', 'f' => 1.0]));
    }

    public function testPrettyOutputEndsWithOneNewline(): void
    {
        $out = CanonicalJson::encode(['a' => 1]);
        self::assertStringEndsWith("}\n", $out);
        self::assertStringNotContainsString("\r", $out);
        self::assertStringContainsString('    "a": 1', $out);
    }

    public function testListOfObjectsSortedByEncoding(): void
    {
        self::assertSame(
            '[{"n":"a"},{"n":"b"}]',
            CanonicalJson::encodeCompact([new Obj(['n' => 'b']), new Obj(['n' => 'a'])]),
        );
    }

    public function testStringCap(): void
    {
        self::assertSame('short', StringCap::apply('short'));
        $long = str_repeat('ä', 201);
        $capped = StringCap::apply($long);
        self::assertMatchesRegularExpression('~^…sha256:[0-9a-f]{16} len:402$~u', $capped);
        self::assertSame(str_repeat('a', 200), StringCap::apply(str_repeat('a', 200)));
    }
}
