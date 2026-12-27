<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Pack;

use CodeSurface\Check\ExtensionFinding;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Pack\CheckedExtension;
use CodeSurface\Pack\Magewire\HookArguments;
use CodeSurface\Pack\Magewire\MagewirePack;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Update hooks of an invented extension that get other arguments in Magewire 3. */
final class HookArgumentsTest extends TestCase
{
    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-hooks-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/src", 0777, true);
        file_put_contents("{$this->base}/composer.json", '{"name": "acme/ext", "autoload": {"psr-4": {"Acme\\\\Ext\\\\": "src/"}}}');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    /** @return iterable<string, array{0: string, 1: ?string}> method, and which argument is reported */
    public static function hooks(): iterable
    {
        yield 'both used' => ['public function updated($value, $name) { if ($name === "city") { $this->load($value); } return $value; }', 'order'];
        yield 'before the update' => ['public function updating($value, $name) { $this->log($name); return $value; }', 'order'];
        yield 'only the value' => ['public function updated($value) { $this->load($value); }', 'order'];
        yield 'in a closure' => ['public function updated($value, $name) { $this->later(fn () => $this->load($name)); }', 'order'];
        yield 'by func_get_args' => ['public function updated() { $this->load(...func_get_args()); }', 'order'];
        yield 'not used' => ['public function updated($value, $name) { $this->load(); return $value; }', null];
        yield 'no parameters' => ['public function updated() { $this->load(); }', null];
        yield 'handed on to the parent' => ['public function updated($value, $name) { $this->load(); return parent::updated($value, $name); }', null];
        yield 'handed on in another order' => ['public function updated($value, $name) { return parent::updated($name, $value); }', 'order'];
        yield 'written for Magewire 3' => ['public function updated($property, $value) { $this->load($property); }', null];
        yield 'not public' => ['protected function updated($value, $name) { $this->load($name); }', null];
        yield 'one property: the value' => ['public function updatedCity($value) { $this->load($value); }', null];
        yield 'one property: its name' => ['public function updatedCity($value, $name) { $this->load($name); }', 'name'];
        yield 'one property: name not used' => ['public function updatedCity($value, $name) { return $value; }', null];
        yield 'one property: null not allowed' => ['public function updatedCity(string $value, string $name) { return $value; }', 'name'];
        yield 'one property: a default is not used for null' => ['public function updatedCity($value, string $name = "") { return $value; }', 'name'];
        yield 'one property: null allowed' => ['public function updatedCity($value, ?string $name) { return $value; }', null];
        yield 'part of a property' => ['public function updatedAddressStreet($value, $name) { $this->load($name); }', 'name'];
        yield 'no such property' => ['public function updatedLabel($a, $b) { $this->load($b); }', null];
    }

    #[DataProvider('hooks')]
    public function testHooks(string $method, ?string $argument): void
    {
        $component = "class Demo extends \\Magewirephp\\Magewire\\Component\n{\n public \$city; public \$address = [];\n $method\n}\n";
        self::assertSame($argument === null ? [] : [$argument], $this->find($component));
        self::assertSame([], $this->find(str_replace('\\Magewirephp\\Magewire\\Component', '\\Acme\\Base\\Other', $component)), 'not a component');
        // Magewire swaps the order back for a component with this attribute; the name stays away
        $bc = "#[\\Magewirephp\\Magewire\\Features\\SupportMagewireBackwardsCompatibility\\HandleBackwardsCompatibility";
        self::assertSame($argument === 'name' ? ['name'] : [], $this->find("$bc]\n$component"));
        self::assertSame($argument === null ? [] : [$argument], $this->find("$bc(enabled: false)]\n$component"));
    }

    /** @return iterable<string, array{0: string, 1: ?string}> */
    public static function plugins(): iterable
    {
        yield 'before, uses them' => ['public function beforeUpdated($subject, $value, $name) { $this->log($name); }', 'order'];
        yield 'before, hands on' => ['public function beforeUpdated($subject, $value, $name) { $this->log(); return [$value, $name]; }', null];
        yield 'before, one property' => ['public function beforeUpdatedCity($subject, $value) { return [trim($value)]; }', null];
        yield 'around, hands on' => ['public function aroundUpdated($subject, callable $proceed, $value, $name) { $this->log(); return $proceed($value, $name); }', null];
        yield 'around, uses one' => ['public function aroundUpdated($subject, callable $proceed, $value, $name) { if ($name) { } return $proceed($value, $name); }', 'order'];
        yield 'after, only the result' => ['public function afterUpdated($subject, $result) { return trim($result); }', null];
        yield 'after, uses the property' => ['public function afterUpdated($subject, $result, $value, $name) { $this->log($name); return $result; }', 'order'];
        yield 'after, uses the name of one property' => ['public function afterUpdatedCity($subject, $result, $value, $name) { $this->log($name); return $result; }', 'name'];
    }

    #[DataProvider('plugins')]
    public function testPlugins(string $method, ?string $argument): void
    {
        self::assertSame($argument === null ? [] : [$argument], $this->find("class Demo\n{\n $method\n}\n"));
    }

    public function testOnlyFromMagewire1To3(): void
    {
        $component = "class Demo extends \\Magewirephp\\Magewire\\Component\n{\n public function updated(\$value, \$name) { \$this->load(\$name); }\n}\n";
        self::assertSame(['order'], $this->find($component));
        self::assertSame([], $this->find($component, '1.13.3', '1.13.4'));
        self::assertSame([], $this->find($component, '3.7.2', '3.8.0'));
    }

    /** @return list<string> which argument the findings are about */
    private function find(string $class, string $from = '1.13.4', string $to = '3.8.1'): array
    {
        file_put_contents("{$this->base}/src/Demo.php", "<?php\nnamespace Acme\\Ext;\n$class");
        $findings = (new MagewirePack())->extensionFindings(new CheckedExtension(
            ExtensionTree::context($this->base), MagewirePack::MAGEWIRE, $from, $to, [], [], [MagewirePack::MAGEWIRE], [['target' => 'Acme\Base\Address', 'plugin' => 'Acme\Ext\Demo']],
            static fn (string $kind, string $key): bool => $key === 'component:Acme\Base\Address',
        ));
        return array_values(array_map(static fn (ExtensionFinding $f): string => (string) $f->details['argument'], array_filter($findings, static fn (ExtensionFinding $f): bool => $f->rule === HookArguments::RULE)));
    }
}
