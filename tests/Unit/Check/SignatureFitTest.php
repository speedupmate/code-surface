<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\SignatureFit;
use CodeSurface\Extractor\PhpApi\Signature;
use PhpParser\NodeFinder;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Compared with what PHP itself says about the same pair of methods. */
final class SignatureFitTest extends TestCase
{
    /** @return iterable<string, array{0: string, 1: string}> own method, method of the new version */
    public static function pairs(): iterable
    {
        yield 'same' => ['function m(array $a)', 'function m(array $a)'];
        yield 'nullable written differently' => ['function m($a, ?Iterator $b = null)', 'function m($a, ?Iterator $b = null)'];
        yield 'another class' => ['function m(array $a)', 'function m(Iterator $a)'];
        yield 'wider parameter' => ['function m(?Traversable $a)', 'function m(Iterator $a)'];
        yield 'narrower parameter' => ['function m(Iterator $a)', 'function m(Traversable $a)'];
        yield 'untyped parameter' => ['function m($a)', 'function m(int|string $a)'];
        yield 'typed where the new one is not' => ['function m(string $a)', 'function m($a)'];
        yield 'new optional parameter' => ['function m()', 'function m(int $a = 1)'];
        yield 'new required parameter' => ['function m()', 'function m(int $a)'];
        yield 'takes the rest' => ['function m(...$all)', 'function m(int $a, $b = null)'];
        yield 'own required parameter' => ['function m($a, $b)', 'function m($a)'];
        yield 'own optional parameter' => ['function m($a, $b = 1)', 'function m($a)'];
        yield 'required where the new one is optional' => ['function m($a)', 'function m($a = 1)'];
        yield 'new return type' => ['function m()', 'function m(): bool'];
        yield 'own return type' => ['function m(): bool', 'function m()'];
        yield 'narrower return type' => ['function m(): ArrayIterator', 'function m(): ?Traversable'];
        yield 'wider return type' => ['function m(): ?bool', 'function m(): bool'];
        yield 'void' => ['function m(): void', 'function m(): int'];
        yield 'void and nothing' => ['function m()', 'function m(): void'];
        yield 'void where a value is expected' => ['function m(): void', 'function m(): mixed'];
        yield 'false is a bool' => ['function m(): false', 'function m(): bool'];
        yield 'array is iterable' => ['function m(iterable $a)', 'function m(array $a)'];
        yield 'by reference' => ['function m($a)', 'function m(&$a)'];
        yield 'static' => ['function m()', 'static function m()'];
        yield 'protected' => ['protected function m()', 'function m()'];
        yield 'final' => ['function m()', 'final function m()'];
        yield 'static return' => ['function m(): static', 'function m(): static'];
    }

    #[DataProvider('pairs')]
    public function testSaysWhatPhpSays(string $own, string $new): void
    {
        $code = "class P { $new {} } class C extends P { $own {} }";
        $bodies = str_replace(' {} }', ' { throw new Exception(); } }', $code);
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($bodies) . ' 2>&1', $out, $exit);
        self::assertSame($exit === 0, self::fit()->fits(self::method($own), self::method($new))[0], implode("\n", $out));
    }

    public function testUnknownClassesAreNotGuessed(): void
    {
        [$fits, $why] = self::fit()->fits(self::method('function m(Acme\Own $a)'), self::method('function m(Acme\Other $a)'));
        self::assertNull($fits);
        self::assertSame('parameter $a is Acme\Other', $why);
    }

    private static function fit(): SignatureFit
    {
        return new SignatureFit(static fn (string $c, string $a): ?bool => str_starts_with(strtolower($c), 'acme') ? null : is_a($c, $a, true));
    }

    /** @return array<string, mixed> */
    private static function method(string $code): array
    {
        $t = new NodeTraverser(new NameResolver());
        $m = (new NodeFinder())->findFirstInstanceOf($t->traverse((array) (new ParserFactory())->createForNewestSupportedVersion()->parse("<?php class X { $code {} }")), ClassMethod::class);
        self::assertInstanceOf(ClassMethod::class, $m);
        return Signature::of($m);
    }
}
