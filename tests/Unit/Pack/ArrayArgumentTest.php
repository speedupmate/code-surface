<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Pack;

use CodeSurface\Check\ExtensionTree;
use CodeSurface\Pack\Magewire\ArrayArgument;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;

/** The `magewire` layout argument of an invented extension. */
final class ArrayArgumentTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-array-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/view/frontend/layout", 0777, true);
        file_put_contents("{$this->base}/composer.json", '{"name": "acme/ext"}');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    public function testOnlyTheArrayFormIsReported(): void
    {
        file_put_contents("{$this->base}/view/frontend/layout/default.xml", <<<'X'
            <page xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"><body>
                <block name="a"><arguments><argument name="magewire" xsi:type="object">Acme\Ext\Magewire\A</argument></arguments></block>
                <block name="b"><arguments><argument name="other" xsi:type="array"><item name="type" xsi:type="object">Acme\Ext\Magewire\A</item></argument></arguments></block>
                <block name="c"><arguments>
                    <argument name="magewire" xsi:type="array">
                        <item name="type" xsi:type="object">\Acme\Ext\Magewire\C</item>
                        <item name="open" xsi:type="boolean">true</item>
                    </argument>
                </arguments></block>
            </body></page>
            X);
        $findings = ArrayArgument::find(ExtensionTree::context($this->base));
        self::assertCount(1, $findings);
        self::assertSame(['magewire.layout.array-argument', 'breaking', 'view/frontend/layout/default.xml', 5], [$findings[0]->rule, $findings[0]->severity, $findings[0]->file, $findings[0]->line]);
        self::assertSame(['component' => 'Acme\Ext\Magewire\C', 'values' => ['open']], $findings[0]->details);
    }
}
