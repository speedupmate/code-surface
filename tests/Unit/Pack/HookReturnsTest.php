<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Pack;

use CodeSurface\Check\ExtensionFinding;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Pack\CheckedExtension;
use CodeSurface\Pack\Magewire\MagewirePack;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Hooks of an invented extension whose return value Magewire 3 ignores. */
final class HookReturnsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-hooks-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/src/Magewire", 0777, true);
        file_put_contents("{$this->base}/composer.json", '{"name": "acme/ext", "autoload": {"psr-4": {"Acme\\\\Ext\\\\": "src/"}}}');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    /** @param list<string> $packages @return list<string> file:line of the findings */
    private function find(string $from = '1.13.4', string $to = '3.7.2', string $package = 'magewirephp/magewire', array $packages = ['magewirephp/magewire']): array
    {
        $findings = (new MagewirePack())->extensionFindings(new CheckedExtension(
            ExtensionTree::context($this->base), $package, $from, $to, ['magewirephp/magewire' => '^1.0'], ['magewirephp/magewire' => '^3.0'], $packages,
            [['target' => 'Acme\Base\Address', 'plugin' => 'Acme\Ext\Magewire\Demo'], ['target' => 'Acme\Base\NotAComponent', 'plugin' => 'Acme\Ext\Magewire\Demo']],
            static fn (string $kind, string $key): bool => $kind === 'magewire' && $key === 'component:Acme\Base\Address',
        ));
        return array_map(static fn (ExtensionFinding $f): string => $f->rule . ' ' . $f->details['method'], array_values(array_filter($findings, static fn (ExtensionFinding $f): bool => $f->rule === 'magewire.hook.return-ignored')));
    }

    private function write(string $body, string $extends = '\Magewirephp\Magewire\Component'): void
    {
        file_put_contents("{$this->base}/src/Magewire/Demo.php", "<?php\nnamespace Acme\\Ext\\Magewire;\nclass Demo" . ($extends === '' ? '' : " extends $extends") . "\n{\n    public \$city;\n    public \$post_code;\n    public \$label;\n$body\n}\n");
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function hooks(): iterable
    {
        yield 'returns what it was given' => ['public function updatedCity($value) { $this->save($value); return $value; }', false];
        yield 'returns nothing' => ['public function updatedCity($value): void { $this->save($value); }', false];
        yield 'returns another value' => ['public function updatedCity($value) { return trim($value); }', true];
        yield 'before the update' => ['public function updatingCity($value) { return trim($value); }', true];
        yield 'of all properties' => ['public function updated($value, $name) { return trim($value); }', true];
        yield 'changed before it is returned' => ['public function updatedCity($value) { $value = trim($value); return $value; }', true];
        yield 'changed in place' => ['public function updatedCity(int $value) { $value++; return $value; }', true];
        yield 'one of two returns' => ['public function updatedCity($value) { if ($value === "") { return null; } return $value; }', true];
        yield 'one side of a ternary' => ['public function updatedCity($value) { return $value ? $value : "x"; }', true];
        yield 'also assigned to the property' => ['public function updatedCity($value) { $this->city = trim($value); return trim($value); }', false];
        yield 'assigned and returned at once' => ['public function updatedCity($value) { return $this->city = trim($value); }', false];
        yield 'changed variable, assigned too' => ['public function updatedCity($value) { $value = trim($value); $this->city = $value; return $value; }', false];
        yield 'a property with another spelling' => ['public function updatedPostCode($value) { $this->post_code = trim($value); return $this->post_code; }', false];
        yield 'the property with a default' => ['public function updatedCity($value) { $this->city = trim($value); return $this->city ?? ""; }', false];
        yield 'the old value with a default, before the update' => ['public function updatingCity($value) { return $this->city ?? ""; }', true];
        yield 'another property assigned' => ['public function updatedCity($value) { $this->label = trim($value); return trim($value); }', true];
        yield 'returns the old value before the update' => ['public function updatingCity($value) { return $this->city; }', true];
        yield 'a cast to the declared type' => ['public function updatedCity(string $value) { return (string) $value; }', false];
        yield 'a cast that changes the type' => ['public function updatedCity($value) { return (bool) $value; }', true];
        yield 'returns of a closure are not its own' => ['public function updatedCity($value) { $this->each(function ($x) { return 1; }); return $value; }', false];
        yield 'not public' => ['protected function updatedCity($value) { return trim($value); }', false];
        yield 'not a hook: no value, no such property' => ['public function updatedText() { return "x"; }', false];
        yield 'another method' => ['public function update($value) { return trim($value); }', false];
    }

    #[DataProvider('hooks')]
    public function testHooks(string $method, bool $reported): void
    {
        $this->write($method);
        self::assertSame($reported ? 1 : 0, count($this->find()));
        $this->write($method, '\Acme\Base\Address');
        self::assertSame($reported ? 1 : 0, count($this->find()), 'a component of a checked package');
        $this->write($method, '\Acme\Base\Other');
        self::assertSame([], $this->find(), 'not a component');
    }

    /** @return iterable<string, array{0: string, 1: bool}> */
    public static function plugins(): iterable
    {
        yield 'around, passes on' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { return $proceed($value); }', false];
        yield 'around, passes on by a variable' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { $result = $proceed($value); $this->log(); return $result; }', false];
        yield 'around, all arguments' => ['public function aroundUpdatedCity($subject, callable $proceed, ...$args) { return $proceed(...$args); }', false];
        yield 'around, returns the value' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { return $value; }', false];
        yield 'around, changes the argument' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { return $proceed(trim($value)); }', true];
        yield 'around, changes the result' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { return trim($proceed($value)); }', true];
        yield 'around, assigns to the component' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { $subject->city = trim($value); return trim($value); }', false];
        yield 'around, assigns to itself' => ['public function aroundUpdatedCity($subject, callable $proceed, $value) { $this->city = trim($value); return trim($value); }', true];
        yield 'after, returns the result' => ['public function afterUpdatedCity($subject, $result) { return $result; }', false];
        yield 'after, returns another value' => ['public function afterUpdatedCity($subject, $result) { return false; }', true];
        yield 'before' => ['public function beforeUpdatedCity($subject, $value) { return [trim($value)]; }', false];
        yield 'another method' => ['public function afterSave($subject, $result) { return false; }', false];
    }

    #[DataProvider('plugins')]
    public function testPlugins(string $method, bool $reported): void
    {
        $this->write($method, '');
        self::assertSame($reported ? 1 : 0, count($this->find()));
    }

    public function testOnlyFromMagewire1To3AndInOneReport(): void
    {
        $this->write('public function updatedCity($value) { return trim($value); }');
        self::assertSame(['magewire.hook.return-ignored updatedCity'], $this->find());
        self::assertSame([], $this->find('1.13.3', '1.13.4'));
        self::assertSame([], $this->find('3.7.2', '3.8.0'));
        self::assertSame([], $this->find('1.0.0', '2.0.0', 'acme/base', ['acme/base', 'magewirephp/magewire']), 'Magewire has its own report');
        self::assertCount(1, $this->find('1.0.0', '2.0.0', 'acme/base', ['acme/base']), 'only the package that brings Magewire 3 is checked');
    }

    public function testMethodsOfOwnTraitsAreReportedOnceWhereTheyAre(): void
    {
        $this->write('use Trims;');
        file_put_contents("{$this->base}/src/Magewire/Trims.php", "<?php\nnamespace Acme\\Ext\\Magewire;\ntrait Trims\n{\n    public function updatedCity(\$value) { return trim(\$value); }\n}\n");
        file_put_contents("{$this->base}/src/Magewire/Second.php", "<?php\nnamespace Acme\\Ext\\Magewire;\nclass Second extends Demo\n{\n    use Trims;\n}\n");
        self::assertSame(['magewire.hook.return-ignored updatedCity'], $this->find());
    }
}
