<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Extractor;

use CodeSurface\Extractor\PhpApi\PhpApiExtractor;
use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Tests\Support\GoldenTestCase;

final class PhpApiExtractorTest extends GoldenTestCase
{
    public function testConstructs(): void
    {
        $result = $this->assertGolden(new PhpApiExtractor(), 'php-api/constructs');
        $items = self::byKey($result, 'php-api');
        $diag = $result->diagnostics['php-api'];
        self::assertSame(1, $diag->get('parse_error'));
        self::assertSame(1, $diag->get('class_alias_dynamic'));

        $init = $items['method:Acme\\PhpApi\\Model\\AbstractThing::init']->attributes;
        self::assertSame('since 2.0, use start()', $init['deprecated']);
        self::assertNull($items['method:Acme\\PhpApi\\Model\\AbstractThing::reference']->attributes['deprecated'], 'a deprecated parameter');
        self::assertSame('{"by_ref":false,"default":"null","name":"callback","promoted":null,"type":"?callable","variadic":false}', CanonicalJson::encodeCompact($init['params'][0]));
        $ref = $items['method:Acme\\PhpApi\\Model\\AbstractThing::reference']->attributes;
        self::assertTrue($ref['abstract']);
        self::assertTrue($ref['by_ref_return']);
        self::assertSame('protected', $ref['visibility']);
        self::assertSame('(Countable&Traversable)|null', $items['method:Acme\\PhpApi\\Model\\AbstractThing::make']->attributes['return_type']);

        foreach (['internal', 'mumble'] as $private) {
            self::assertArrayNotHasKey("method:Acme\\PhpApi\\Model\\AbstractThing::$private", $items);
        }
        self::assertArrayNotHasKey('method:Acme\\PhpApi\\Model\\Concerns\\Talks::mumble', $items);
        self::assertArrayHasKey('method:Acme\\PhpApi\\Model\\Concerns\\Talks::say', $items);
        self::assertArrayNotHasKey('const:Acme\\PhpApi\\Model\\AbstractThing::HIDDEN', $items);
        self::assertArrayNotHasKey('property:Acme\\PhpApi\\Model\\AbstractThing::$hidden', $items);
        self::assertArrayNotHasKey('property:Acme\\PhpApi\\Model\\AbstractThing::$secret', $items);
        self::assertArrayHasKey('property:Acme\\PhpApi\\Model\\AbstractThing::$inner', $items);
        self::assertSame(['get', 'set'], $items['property:Acme\\PhpApi\\Model\\AbstractThing::$fullName']->attributes['hooks']);
        self::assertSame('string', $items['const:Acme\\PhpApi\\Model\\AbstractThing::NAME']->attributes['type']);
        self::assertTrue($items['const:Acme\\PhpApi\\Model\\AbstractThing::NAME']->attributes['final']);
        self::assertFalse($items['property:Acme\\PhpApi\\Model\\AbstractThing::$count']->attributes['has_default']);
        self::assertTrue($items['property:Acme\\PhpApi\\Model\\AbstractThing::$label']->attributes['has_default']);
        self::assertSame("'red'", $items['case:Acme\\PhpApi\\Model\\Color::Red']->attributes['value']);
        self::assertSame('string', $items['class:Acme\\PhpApi\\Model\\Color']->attributes['enum_backing']);
        self::assertSame('use label()', $items['method:Acme\\PhpApi\\Model\\Color::jsonSerialize']->attributes['deprecated']);
        self::assertTrue($items['class:Acme\\PhpApi\\Model\\Value']->attributes['readonly']);
        self::assertTrue($items['property:Acme\\PhpApi\\Model\\Value::$value']->attributes['readonly']);
        self::assertSame(['Countable', 'Stringable'], $items['class:Acme\\PhpApi\\Api\\ThingInterface']->attributes['extends']);
        self::assertTrue($items['class:Acme\\PhpApi\\Api\\ThingInterface']->attributes['api']);
        self::assertSame('Acme\\PhpApi\\Model\\Value', $items['alias:Acme\\Old\\Value']->attributes['target']);
        self::assertSame('Acme\\PhpApi\\Model\\Color', $items['alias:Acme\\Old\\Color']->attributes['target']);
        self::assertArrayHasKey('alias:Acme\\Old\\Thing', $items);
        self::assertSame('Acme\\PhpApi\\Model\\Value', $items['alias:Acme\\Legacy\\Widget']->attributes['target']);
        self::assertSame('Acme\\PhpApi\\Model\\Color', $items['alias:Acme\\Legacy\\Gadget']->attributes['target']);
        self::assertSame('RuntimeException', $items['alias:Acme\\Legacy\\Exception\\MissingException']->attributes['target']);
        self::assertSame('PHP_EOL', $items['function:Acme\\PhpApi\\helper']->attributes['params'][0]->values['default']);

        $golden = (string) file_get_contents(self::FIXTURES . '/php-api/constructs/expected.json');
        self::assertStringNotContainsString('body content', $golden);
        self::assertStringNotContainsString('hidden', $golden);

        // @method docblock members (php-api 2): types resolved through use imports; declared methods win
        $m = static fn (string $k): array => $items["method:Acme\\Constructs\\Model\\Order::$k"]->attributes;
        self::assertTrue($m('getCustomerEmail')['magic']);
        self::assertSame('string', $m('getCustomerEmail')['return_type']);
        self::assertSame('static', $m('setCustomerEmail')['return_type'], '$this');
        self::assertSame('Acme\\Constructs\\Api\\ThingInterface|null', $m('getThing')['return_type']);
        self::assertTrue($m('load')['static']);
        self::assertFalse($m('getRealOne')['magic'], 'the declared method, not the tag');
        self::assertNull($m('getRealOne')['doc_return_type'], 'a native return type wins');
        self::assertNull($m('getDocumentedThing')['return_type']);
        self::assertSame('Acme\\Constructs\\Api\\ThingInterface|null', $m('getDocumentedThing')['doc_return_type'], 'php-api 3: docblock @return, resolved through use imports');
    }
}
