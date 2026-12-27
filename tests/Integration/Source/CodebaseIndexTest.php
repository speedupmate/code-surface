<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Codebase\CodebaseRepo;
use CodeSurface\Source\GitReader;
use CodeSurface\Store\SurfacesBranch;
use CodeSurface\Support\Paths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/** `codebase index` writes a branch per codebase; `codebase find` and the MCP tool answer from all of them. */
final class CodebaseIndexTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/code-surface-codebases-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->dir);
    }

    public function testIndexAndFind(): void
    {
        $this->codebase('acme-pay', [
            'composer.json' => '{"name": "acme/pay", "description": "Payments", "require": {"magento/module-quote": "*"}, "autoload": {"psr-4": {"Acme\\\\Pay\\\\": ""}}}',
            'registration.php' => "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Acme_Pay', __DIR__);\n",
            'Model/Base.php' => "<?php\nnamespace Acme\\Pay\\Model;\nabstract class Base\n{\n}\n",
            'Model/Pay.php' => "<?php\nnamespace Acme\\Pay\\Model;\nclass Pay extends Base\n{\n    public function __construct(private \\Magento\\Checkout\\Model\\Session \$session, private \\Magento\\Framework\\Lock\\LockManagerInterface \$lock)\n    {\n    }\n"
                . "    public function run(int \$id = 1): ?string\n    {\n        \$this->lock->lock('a');\n        \$this->session->getQuote()->collectTotals();\n        return null;\n    }\n}\n",
            'etc/crontab.xml' => "<config>\n<group id=\"default\">\n<job name=\"acme_clean\" instance=\"Acme\\Pay\\Model\\Pay\" method=\"run\"><schedule>0 3 * * *</schedule></job>\n</group>\n</config>\n",
            'test/Stubs/LockManagerInterface.php' => "<?php\nnamespace Magento\\Framework\\Lock;\ninterface LockManagerInterface\n{\n    public function lock(\$n);\n}\n",
            'vendor/other/Thing.php' => "<?php\nnamespace Other;\nclass VendoredThing\n{\n}\n",
        ]);
        $this->codebase('acme-notes', ['registration.php' => "<?php\n", 'Note.php' => "<?php\nnamespace Acme;\nclass Note extends \\Magento\\Framework\\DataObject\n{\n}\n"]);
        $out = $this->run_('index', "$this->dir/acme-pay", '--no-check');
        self::assertStringContainsString('surface/acme-pay: ', $out);
        $this->run_('index', "$this->dir/acme-notes", '--no-check');
        self::assertStringContainsString('unchanged', $this->run_('index', "$this->dir/acme-notes", '--no-check'), 'the same commit gives the same branch');

        $repo = new CodebaseRepo(["$this->dir/x-private.git"]);
        self::assertSame(['acme-notes', 'acme-pay'], $repo->names());
        self::assertSame([], SurfacesBranch::all(new GitReader("$this->dir/x-private.git")), 'no release');
        self::assertSame(['acme/pay'], $repo->manifest('acme-pay')['packages']);

        $lines = static fn (string ...$words): array => array_map(static fn (array $c): array => $c['lines'], $repo->find(array_values($words), ['uses', 'offers'])['codebases']);
        self::assertSame(['acme-pay' => ['chained-call Magento\Checkout\Model\Session::getQuote->collectTotals Model/Pay.php:11']], $lines('getquote', 'collectTotals'), 'later calls of a chain, in any case');
        self::assertContains('instance-call Magento\Framework\Lock\LockManagerInterface::lock Model/Pay.php:10', $lines('LockManagerInterface')['acme-pay'], 'a stub in the tests does not hide it');
        self::assertContains('extends Acme\Pay\Model\Base a class of this codebase Model/Pay.php:3', $lines('extends', 'Base')['acme-pay']);
        self::assertContains('php-api method:Acme\Pay\Model\Pay::run public (int $id = 1): ?string Model/Pay.php:8', $lines('Pay::run')['acme-pay']);
        self::assertSame(['acme-notes'], array_keys($lines('extends', 'DataObject')));
        self::assertSame(['requires magento/module-quote * composer.json:1'], $lines('requires', 'quote')['acme-pay'], 'a word that says what a line is counts only there');
        self::assertSame(['acme-pay' => ['cron job:default/acme_clean instance=Acme\Pay\Model\Pay method=run schedule=0 3 * * * etc/crontab.xml:3']], $lines('cron'), 'one word, and each declaration once');
        self::assertSame(['acme-pay'], array_keys($lines('plugin', 'x') + $lines('Acme', 'extends')));
        self::assertSame([], $lines('VendoredThing'), 'third-party code is not part of the codebase');
        self::assertSame(['searched' => 2, 'total' => 0, 'codebases' => []], $repo->find(['no-such-thing'], ['uses']));
        self::assertSame(['uses' => 0, 'collecttotals' => 1], $repo->find(['uses', 'collecttotals'], ['uses'])['words'], 'which word has no line');
        self::assertStringStartsWith('extends ', $lines('Acme\\Pay\\Model\\Base')['acme-pay'][0], 'uses before declarations');
        $limited = $repo->find(['Acme'], ['offers'], null, 1);
        self::assertGreaterThan(1, $limited['codebases']['acme-pay']['total']);
        self::assertCount(1, $limited['codebases']['acme-pay']['lines'], 'all are counted, one is shown');

        $answer = $this->mcp(['query' => 'extends DataObject']);
        self::assertSame([2, 1], [$answer['searched'], $answer['with_match']]);
        self::assertArrayNotHasKey('limits', $answer);
        $none = $this->mcp(['query' => 'extends NoSuchThing']);
        self::assertStringContainsString('not what a method does', $none['limits'], 'what the index cannot say, when nothing is found');
        self::assertStringContainsString('0 lines', $none['hint']);
        self::assertSame(['acme-notes', 'acme-pay'], array_column($this->mcp([])['items'], 'codebase'));
    }

    /** Codebases of different owners can be in different repositories; the search reads all private ones in the folder. */
    public function testSeveralRepositories(): void
    {
        $this->codebase('acme-pay', ['a.php' => "<?php\nnamespace Acme;\nclass Pay extends \\Magento\\Framework\\DataObject\n{\n}\n"]);
        $this->codebase('other-pay', ['registration.php' => "<?php\n\\Magento\\Framework\\Component\\ComponentRegistrar::register(\\Magento\\Framework\\Component\\ComponentRegistrar::MODULE, 'Other_Pay', __DIR__);\n", 'etc/di.xml' => "<config>\n<type name=\"Magento\\Framework\\DataObject\"><plugin name=\"p\" type=\"Other\\Pay\"/></type>\n</config>\n", 'b.php' => "<?php\nnamespace Other;\nclass Pay\n{\n    public function afterGetData(\\Magento\\Framework\\DataObject \$s, \$r)\n    {\n        return \$r;\n    }\n}\n"]);
        $this->run_('index', "$this->dir/acme-pay", '--no-check');
        $this->run_('index', "$this->dir/other-pay", '--no-check', "--repo=$this->dir/other-private.git");
        $this->run_('index', "$this->dir/other-pay", '--no-check', '--name=acme-pay', "--repo=$this->dir/other-private.git");
        $this->run_('index', "$this->dir/other-pay", '--no-check', '--name=third', "--repo=$this->dir/not/this-private.git");

        self::assertSame(["$this->dir/x-private.git", "$this->dir/other-private.git"], CodebaseRepo::paths("$this->dir/x-private.git"));
        $rows = $this->mcp([])['items'];
        self::assertSame(['acme-pay', 'other-pay'], array_column($rows, 'codebase'));
        $all = $this->mcp(['query' => 'DataObject']);
        self::assertSame([2, ['acme-pay', 'other-pay']], [$all['searched'], array_keys($all['codebases'])]);
        self::assertStringContainsString('extends', implode("\n", $all['codebases']['acme-pay']['lines']), 'the first repository counts');
        self::assertSame(['acme-pay'], array_keys($this->mcp(['query' => 'extends DataObject'])['codebases']), 'a type word counts over all repositories');
        self::assertSame(['other-pay'], array_keys($this->mcp(['query' => 'plugin DataObject'])['codebases']));
        self::assertStringNotContainsString('other-pay', $this->run_('list'), 'one repository, when it is named');
    }

    public function testRefusals(): void
    {
        $this->codebase('acme-pay', ['a.php' => "<?php\n"]);
        foreach ([[['index', "$this->dir/acme-pay", "--repo=$this->dir/public.git"], 'ends in private'], [['index', "$this->dir/acme-pay", '--name=../x'], 'Not usable as a name'], [['find', 'x', '--in=other'], 'Not a part of the index']] as [$args, $message]) {
            $p = $this->process($args);
            self::assertNotSame(0, $p->run());
            self::assertStringContainsString($message, (string) preg_replace('~\s+~', ' ', $p->getErrorOutput()));
        }
    }

    /** @param array<string, string> $files */
    private function codebase(string $name, array $files): void
    {
        foreach ($files as $f => $content) {
            @mkdir(dirname("$this->dir/$name/$f"), 0777, true);
            file_put_contents("$this->dir/$name/$f", $content);
        }
        $git = ['git', '-c', 'user.name=t', '-c', 'user.email=t@localhost', '-c', 'commit.gpgsign=false'];
        foreach ([['init', '-q'], ['add', '-A', '-f'], ['commit', '-q', '-m', 'one']] as $args) {
            (new Process([...$git, ...$args], "$this->dir/$name"))->mustRun();
        }
        file_put_contents("$this->dir/$name/uncommitted.php", "<?php\nclass VendoredThing\n{\n}\n");
    }

    private function run_(string ...$args): string
    {
        return $this->process(array_values($args))->mustRun()->getOutput();
    }

    /** @param list<string> $args */
    private function process(array $args): Process
    {
        $repo = array_filter($args, static fn (string $a): bool => str_starts_with($a, '--repo=')) === [] ? ["--repo=$this->dir/x-private.git"] : [];
        return new Process([PHP_BINARY, dirname(__DIR__, 3) . '/bin/code-surface', 'codebase', ...$args, ...$repo], null, ['CODE_SURFACE_DATA' => "$this->dir/data"]);
    }

    /** @param array<string, mixed> $arguments @return array<string, mixed> */
    private function mcp(array $arguments): array
    {
        $p = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/bin/code-surface', 'mcp'], null, ['CODE_SURFACE_DATA' => "$this->dir/data", 'CODE_SURFACE_SURFACES_REPO_PRIVATE' => "$this->dir/x-private.git"]);
        $p->setInput(json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'search_codebases', 'arguments' => (object) $arguments]]) . "\n");
        $r = json_decode($p->mustRun()->getOutput(), true);
        self::assertFalse($r['result']['isError'] ?? false, $r['result']['content'][0]['text'] ?? '');
        return json_decode($r['result']['content'][0]['text'], true);
    }
}
