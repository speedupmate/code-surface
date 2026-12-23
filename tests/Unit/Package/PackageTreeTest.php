<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Package;

use CodeSurface\Package\FileSelector;
use CodeSurface\Tests\Support\GoldenTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PackageTreeTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function globs(): iterable
    {
        yield 'src/Test deep' => ['src/Test/**', 'src/Test/Unit/A.php', true];
        yield 'src/Test sibling' => ['src/Test/**', 'src/TestHelper.php', false];
        yield 'tailwind anywhere' => ['**/tailwind/**', 'src/view/frontend/tailwind/a/b.css', true];
        yield 'tailwind at root' => ['**/tailwind/**', 'tailwind/x.js', true];
        yield 'tailwind name only' => ['**/tailwind/**', 'src/tailwind.css', false];
        yield 'single star no slash' => ['src/*.php', 'src/a/b.php', false];
        yield 'single star' => ['src/*.php', 'src/a.php', true];
        yield 'dot gitlab' => ['.gitlab/**', '.gitlab/issue_templates/x.md', true];
    }

    #[DataProvider('globs')]
    public function testGlob(string $glob, string $path, bool $excluded): void
    {
        self::assertSame($excluded, (new FileSelector([$glob]))->isExcluded($path));
    }

    public function testTreeWalkMetadataAndSelection(): void
    {
        $tree = GoldenTestCase::tree(__DIR__ . '/../../fixtures/dummy/basic/package', '2.0.0');
        self::assertSame(['composer.json', 'src/etc/module.xml', 'src/registration.php'], $tree->files);
        self::assertSame('acme/dummy', $tree->metadata->name);
        self::assertSame('2.0.0', $tree->metadata->version);
        self::assertSame([['name' => 'Acme_Dummy', 'path' => 'src']], $tree->metadata->modules);
        self::assertSame(['acme/base' => '^1.0', 'php' => '>=8.2'], $tree->metadata->requires);
        self::assertSame('etc/module.xml', $tree->metadata->pathInModule('src/etc/module.xml'));
        $sel = $tree->selection()->values;
        self::assertContains('src/Test/**', $sel['excludes']);
        self::assertSame(['json' => 1, 'php' => 1, 'xml' => 1], $sel['files']->values);
    }
}
