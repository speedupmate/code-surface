<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ConstraintCheck;
use CodeSurface\Check\ExtensionFinding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An invented extension's composer.json against invented releases of a package it requires. */
final class ConstraintCheckTest extends TestCase
{
    /** @param array<string, string> $require */
    private static function check(array $require): ConstraintCheck
    {
        $composer = ['name' => 'acme/ext', 'require-dev' => ['acme/base' => '^9.0'], 'require' => $require];
        return new ConstraintCheck($composer, json_encode($composer, JSON_PRETTY_PRINT) ?: '');
    }

    /** @return iterable<string, array{0: array<string, string>, 1: array<string, string>, 2: list<string>}> */
    public static function cases(): iterable
    {
        yield 'allowed' => [['acme/base' => '^2.0 || ^3.0'], [], []];
        yield 'any version' => [['acme/base' => '*'], [], []];
        yield 'not required: the development requirement does not count' => [['acme/other' => '^1.0'], [], []];
        yield 'excluded' => [['acme/base' => '^2.0'], [], ['extension.require.excludes-target']];
        yield 'excluded by an upper end' => [['acme/base' => '>=2.0 <3.0'], [], ['extension.require.excludes-target']];
        yield 'a branch is not compared' => [['acme/base' => 'dev-main'], [], []];
        yield 'an alias of a branch is not compared' => [['acme/base' => '3.x-dev'], [], []];
        yield 'unreadable' => [['acme/base' => '^^2'], [], ['extension.require.unreadable']];
        yield 'both require a package, no common version' => [['acme/base' => '^3.0', 'acme/lib' => '^1.0'], ['acme/lib' => '~3.7.2'], ['extension.require.conflicts-with-target']];
        yield 'both require a package, a common version' => [['acme/base' => '^3.0', 'acme/lib' => '^1.0 || ^3.0'], ['acme/lib' => '~3.7.2'], []];
        yield 'compared as versions, not as text' => [['acme/base' => '^3.0', 'acme/lib' => '>=1.9'], ['acme/lib' => '~1.10.0'], []];
        yield 'no common PHP version' => [['acme/base' => '^3.0', 'php' => '~8.1.0||~8.2.0'], ['php' => '~8.3.0||~8.4.0'], ['extension.require.php-excluded']];
        yield 'PHP partly' => [['acme/base' => '^3.0', 'php' => '~8.3.0'], ['php' => '~8.3.0||~8.4.0||~8.5.0'], ['extension.require.php-partly']];
        yield 'all PHP versions' => [['acme/base' => '^3.0', 'php' => '>=8.1'], ['php' => '~8.3.0||~8.4.0'], []];
        yield 'an open PHP requirement of the release names no line the extension misses' => [['acme/base' => '^3.0', 'php' => '~8.3.0'], ['php' => '>=8.1'], []];
    }

    /** @param array<string, string> $require @param array<string, string> $target @param list<string> $rules */
    #[DataProvider('cases')]
    public function testRules(array $require, array $target, array $rules): void
    {
        self::assertSame($rules, array_map(static fn (ExtensionFinding $f): string => $f->rule, self::check($require)->package('acme/base', '3.0.0', 'acme/base 3.0.0', $target)));
    }

    public function testNamesTheLineAndWhatIsMissing(): void
    {
        $findings = self::check(['php' => '~8.3.0', 'acme/base' => '^2.0'])->package('acme/base', '3.0.0', 'acme/base 3.0.0', ['php' => '~8.3.0||~8.5.0']);
        self::assertSame([['breaking', 8], ['possibly-breaking', 7]], array_map(static fn (ExtensionFinding $f): array => [$f->severity, $f->line], $findings), 'in require, not in require-dev');
        self::assertSame('composer.json requires acme/base ^2.0, which does not allow 3.0.0.', $findings[0]->message);
        self::assertSame(['8.5'], $findings[1]->details['excluded_php']);
        self::assertSame('composer.json requires acme/base ^2.0, which does not allow 3.0.0 (Release 7).', self::check(['acme/base' => '^2.0'])->allows('acme/base', '3.0.0', 'Release 7')[0]->message);
    }
}
