<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ExtensionFinding;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\LostLibraries;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** An invented extension that uses classes of an invented library its platform no longer installs. */
final class LostLibrariesTest extends TestCase
{
    private const BEFORE = ['old/mail' => ['Old\Mail\\'], 'old/mime' => ['Old\Mail\Mime\\'], 'kept/log' => ['Kept\\'], 'moved/text' => ['Moved\Text\\']];
    private const AFTER = ['kept/log' => ['Kept\\'], 'new/text' => ['Moved\Text\\']];

    private string $base;

    protected function setUp(): void
    {
        $this->base = (string) realpath(sys_get_temp_dir()) . '/code-surface-lost-' . bin2hex(random_bytes(4));
        mkdir("{$this->base}/src", 0777, true);
        file_put_contents("{$this->base}/composer.json", '{"name": "acme/ext", "autoload": {"psr-4": {"Acme\\\\Ext\\\\": "src/"}}}');
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->base);
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function code(): iterable
    {
        yield 'a static call through an import' => ['use Old\Mail\Message; class A { function a($x) { return Message::fromString($x); } }', ['Old\Mail\Message']];
        yield 'new' => ['class A { function a() { return new \Old\Mail\Message(); } }', ['Old\Mail\Message']];
        yield 'a parent class' => ['class A extends \Old\Mail\Message {}', ['Old\Mail\Message']];
        yield 'an interface' => ['class A implements \Old\Mail\Sends {}', ['Old\Mail\Sends']];
        yield 'a constant' => ['class A { function a() { return \Old\Mail\Message::TYPE; } }', ['Old\Mail\Message']];
        yield 'asked for in the constructor' => ['class A { function __construct(\Old\Mail\Message $m) {} }', ['Old\Mail\Message']];
        yield 'optional in the constructor' => ['class A { function __construct(?\Old\Mail\Message $m = null) {} }', []];
        yield 'a type elsewhere, instanceof, catch, the name' => ['class A { function a(\Old\Mail\Message $m) { try { return $m instanceof \Old\Mail\Message ? \Old\Mail\Message::class : 0; } catch (\Old\Mail\Failed $e) {} } }', []];
        yield 'tested for first' => ['class A { function a() { return class_exists(\Old\Mail\Message::class) ? new \Old\Mail\Message() : null; } }', []];
        yield 'still installed' => ['class A { function a() { return new \Kept\Logger(); } }', []];
        yield 'now in another package' => ['class A { function a() { return new \Moved\Text\Table(); } }', []];
        yield 'a namespace that only starts the same' => ['class A { function a() { return new \Old\Mailing\Message(); } }', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('code')]
    public function testClasses(string $code, array $expected): void
    {
        self::assertSame($expected, array_map(static fn (ExtensionFinding $f): string => (string) $f->details['class'], $this->find($code)));
    }

    public function testFinding(): void
    {
        [$f] = $this->find("class A\n{\n    function a() { return new \\Old\\Mail\\Mime\\Part(); }\n    function b() { return new \\Old\\Mail\\Mime\\Part(); }\n}");
        self::assertSame(['extension.library.not-installed', 'possibly-breaking', 'src/A.php', 5, 'old/mime'], [$f->rule, $f->severity, $f->file, $f->line, $f->details['package']]);
        self::assertStringContainsString('Platform 2.0 no longer installs', $f->message);
    }

    public function testARequiredLibraryIsInstalled(): void
    {
        self::assertSame([], $this->find('class A extends \Old\Mail\Message {}', ['old/mail' => '^2.0']));
    }

    /** @param array<string, string> $requires @return list<ExtensionFinding> */
    private function find(string $code, array $requires = []): array
    {
        file_put_contents("{$this->base}/src/A.php", "<?php\nnamespace Acme\\Ext;\n$code\n");
        return LostLibraries::find(ExtensionTree::context($this->base), self::BEFORE, self::AFTER, $requires, 'Platform 2.0');
    }
}
