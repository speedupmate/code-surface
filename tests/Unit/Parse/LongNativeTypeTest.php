<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Parse;

use CodeSurface\Check\CallerAwareRating;
use CodeSurface\Check\ChainIndex;
use CodeSurface\Parse\Php\CanonicalPrinter;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PhpParser\Node;
use PhpParser\ParserFactory;
use PHPUnit\Framework\TestCase;

/** A native type over 200 characters is kept as the list of its union members, and read as that union. */
final class LongNativeTypeTest extends TestCase
{
    private const NS = 'Magento\\PaymentServicesPaypal\\Api\\Data\\';

    public function testPrinterKeepsEveryMember(): void
    {
        $names = ['PaymentConfigHostedFieldsInterface', 'PaymentConfigApplePayInterface', 'PaymentConfigGooglePayInterface', 'PaymentConfigSmartButtonsInterface', 'PaymentConfigFastlaneInterface'];
        $code = '<?php interface I { public function getConfigItem(): ' . implode('|', array_map(static fn (string $n): string => '\\' . self::NS . $n, $names)) . '|null; }';
        $stmts = (new ParserFactory())->createForNewestSupportedVersion()->parse($code) ?? [];
        $method = $stmts[0] instanceof Node\Stmt\Interface_ ? $stmts[0]->getMethods()[0] : null;
        $type = (new CanonicalPrinter())->typeCapped($method?->returnType);
        self::assertIsArray($type, 'over 200 characters: a list');
        self::assertSame([...array_map(static fn (string $n): string => self::NS . $n, $names), 'null'], $type, 'every class and null, in order');
        self::assertSame('?int', (new CanonicalPrinter())->typeCapped(new Node\NullableType(new Node\Identifier('int'))), 'short types stay strings');
    }

    public function testRatingAndChainsReadTheList(): void
    {
        $a = self::NS . str_repeat('A', 60) . 'Interface';
        $b = self::NS . str_repeat('B', 60) . 'Interface';
        $c = self::NS . str_repeat('C', 60) . 'Interface';
        $rating = new CallerAwareRating(static fn (string $x, string $y): ?bool => null);
        self::assertTrue($rating->widens([$a, $b], [$a, $b, $c]), 'adding a member widens');
        self::assertFalse($rating->widens([$a, $b, $c], [$a, $b]), 'dropping a member does not; a list is not "untyped"');
        self::assertFalse($rating->widens([$a, $b, $c], [$a, 'null']));

        $chain = new ChainIndex();
        $chain->add(S::make('2.4.9', [
            ['php-api', 'class:Acme\\Config', S::klass([], 'interface')],
            ['php-api', 'method:Acme\\Config::getConfigItem', ['return_type' => [$a, $b, 'null']] + S::method([], null)],
            ['php-api', 'class:' . $a, S::klass([], 'interface')],
            ['php-api', 'method:' . $a . '::getCode', S::method([], 'string')],
        ], [], 9, 'magento/module-payment-services-paypal'));
        self::assertSame([$a, $b], $chain->returnClasses('method:Acme\\Config::getConfigItem'));
        self::assertSame(['method:' . $a . '::getCode'], $chain->chain('Acme\\Config', 'getConfigItem', ['getCode']));
    }
}
