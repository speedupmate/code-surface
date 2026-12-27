<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Check;

use CodeSurface\Check\ChainIndex;
use CodeSurface\Check\Checker;
use CodeSurface\Check\CheckService;
use CodeSurface\Check\ExtensionTree;
use CodeSurface\Check\NewVersion;
use CodeSurface\Check\NullableParameters;
use CodeSurface\Check\PhpUsages;
use CodeSurface\Check\XmlUsages;
use CodeSurface\Diff\Differ;
use CodeSurface\Diff\Rules\RuleBook;
use CodeSurface\Extractor\ExtractionContext;
use CodeSurface\Parse\Php\ClassIndex;
use CodeSurface\Snapshot\Obj;
use CodeSurface\Tests\Support\SnapshotJson as S;
use PHPUnit\Framework\TestCase;

/** What a change means where the extension uses it, with the to-versions of all checked packages at hand. */
final class UsageRatingTest extends TestCase
{
    private const EL = ['actions' => [], 'after' => null, 'as' => null, 'before' => null, 'cacheable' => null, 'class' => null, 'ifconfig' => null, 'parent' => null, 'template' => null];

    private string $folder = '';

    protected function tearDown(): void
    {
        foreach ([...glob("$this->folder/src/*/*/*/*") ?: [], ...glob("$this->folder/src/*/*/*") ?: [], ...glob("$this->folder/src/*/*") ?: [], ...glob("$this->folder/src/*") ?: [], ...glob("$this->folder/*") ?: []] as $f) {
            is_file($f) && unlink($f);
        }
        exec('find ' . escapeshellarg($this->folder) . ' -type d -empty -delete');
    }

    /** A member that left its class: still there through a parent or a trait of another package, or really gone. */
    public function testMemberMovedToAnotherPackage(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own extends \Acme\Pkg\Model\Item {
            public function run() {
                $this->save();
                $this->load(1, true);
                $this->load(1);
                return $this->find();
            }
            public function other() { $this->find(); $this->gone(); return self::class; }
        }']);
        $c = 'Acme\\Pkg\\Model\\Item';
        $old = [['php-api', "class:$c", S::klass(['Acme\\Base\\Model'])], ['php-api', "method:$c::save", S::method()],
            ['php-api', "method:$c::load", S::method([S::param('id', 'int'), S::param('force', 'bool', 'false')])],
            ['php-api', "method:$c::find", S::method([], 'Acme\\Pkg\\Old')], ['php-api', "method:$c::gone", S::method()]];
        $new = [['php-api', "class:$c", S::klass(['Acme\\Base\\Model'])]];
        $base = S::make('5.0.0', [
            ['php-api', 'class:Acme\\Base\\Model', ['traits' => ['Acme\\Base\\Loads']] + S::klass()], ['php-api', 'class:Acme\\Base\\Loads', S::klass([], 'trait')],
            ['php-api', 'method:Acme\\Base\\Model::save', S::method()], ['php-api', 'method:Acme\\Base\\Loads::load', S::method([S::param('id', 'int')])],
            ['php-api', 'method:Acme\\Base\\Loads::find', S::method([], 'Acme\\Base\\New')],
        ], package: 'acme/base');

        $alone = $this->check($ext, $old, $new);
        self::assertSame('possibly-breaking', $alone["method:$c::save src/Model/Own.php:4"][0]);
        self::assertStringContainsString('may be inherited from Acme\\Base\\Model', $alone["method:$c::save src/Model/Own.php:4"][1]);

        $f = $this->check($ext, $old, $new, [$base]);
        self::assertSame(['additive', 'still there, now declared as Acme\\Base\\Model::save'], $f["method:$c::save src/Model/Own.php:4"]);
        self::assertSame('possibly-breaking', $f["method:$c::load src/Model/Own.php:5"][0], 'passes the parameter that is gone');
        self::assertStringEndsWith('PHP ignores the extra argument, the method no longer uses it', $f["method:$c::load src/Model/Own.php:5"][1]);
        self::assertSame('additive', $f["method:$c::load src/Model/Own.php:6"][0], 'does not pass it');
        self::assertSame('possibly-breaking', $f["method:$c::find src/Model/Own.php:7"][0], 'uses the result, which is another class now');
        self::assertSame('additive', $f["method:$c::find src/Model/Own.php:9"][0], 'ignores the result');
        self::assertSame(['breaking', null], $f["method:$c::gone src/Model/Own.php:9"]);
    }

    /** The last parameter of a method is gone: only an argument in the middle moves the others. */
    public function testRemovedParameterOfACalledMethod(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own { public function run(\Acme\Pkg\Item $i) {
            $i->last(1, 2);
            $i->last(1);
            $i->first(1, 2);
        } }']);
        $c = 'Acme\\Pkg\\Item';
        $f = $this->check($ext, [['php-api', "class:$c", S::klass()], ['php-api', "method:$c::last", S::method([S::param('a'), S::param('b')])], ['php-api', "method:$c::first", S::method([S::param('a'), S::param('b')])]],
            [['php-api', "class:$c", S::klass()], ['php-api', "method:$c::last", S::method([S::param('a')])], ['php-api', "method:$c::first", S::method([S::param('b')])]]);
        self::assertSame(['possibly-breaking', 'additive', 'breaking'], [$f["method:$c::last src/Model/Own.php:3"][0], $f["method:$c::last src/Model/Own.php:4"][0], $f["method:$c::first src/Model/Own.php:5"][0]]);
    }

    public function testInheritedProperties(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own extends \Acme\Pkg\Item {
            private $mine;
            public function run() {
                $this->session->get();
                $this->mine = $this->kept;
                $this->flag = true;
                return $this->moved;
            }
        }']);
        $c = 'Acme\\Pkg\\Item';
        $p = ['api' => false, 'default' => null, 'deprecated' => null, 'has_default' => false, 'hooks' => [], 'readonly' => false, 'static' => false, 'type' => null, 'visibility' => 'protected'];
        $old = [['php-api', "class:$c", S::klass(['Acme\\Pkg\\Base'])], ['php-api', 'class:Acme\\Pkg\\Base', S::klass()]];
        $names = static fn (string $class, string ...$names): array => array_map(static fn (string $n): array => ['php-api', "property:$class::\$$n", $p], $names);
        $f = $this->check($ext, [...$old, ...$names($c, 'session', 'mine', 'kept', 'flag', 'moved')], [...$old, ...$names($c, 'kept'), ...$names('Acme\\Pkg\\Base', 'moved')]);
        ksort($f);
        self::assertSame(["property:$c::\$flag src/Model/Own.php:7", "property:$c::\$moved src/Model/Own.php:8", "property:$c::\$session src/Model/Own.php:5"], array_keys($f));
        self::assertSame(['possibly-breaking', 'additive', 'breaking'], array_column($f, 0));
    }

    /** The package a member may be inherited from is added to the check. */
    public function testMissingParentIsAskedFor(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own extends \Acme\Pkg\Model\Item { public function run() { $this->save(); } }']);
        $c = 'Acme\\Pkg\\Model\\Item';
        $chain = new ChainIndex();
        $chain->add(S::make('1.0.0', [['php-api', "class:$c", S::klass(['Acme\\Base\\Model'])], ['php-api', "method:$c::save", S::method()]]));
        $new = new NewVersion();
        $new->add(S::make('2.0.0', [['php-api', "class:$c", S::klass(['Acme\\Base\\Model'])]]));
        $raws = array_filter((new PhpUsages())->extract($ext), static fn ($r): bool => $r->how === 'inherited-call');
        self::assertSame([], CheckService::chainNeeds($raws, $chain));
        self::assertSame(['Acme\\Base\\Model' => 1], CheckService::chainNeeds($raws, $chain, $new));
    }

    public function testOverrides(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own extends \Acme\Pkg\Model\Item {
            public function __construct(\Acme\Pkg\A $a) { parent::__construct($a); }
            public function copy($from, ?\Acme\Pkg\A $target = null) {}
            public function write(array $record): void {}
            public function enabled() { return true; }
            public function fresh() {}
            public function done(\Acme\Ext\Model\Mine $m): \Acme\Ext\Model\Mine { return $m; }
        }', 'Model/Mine.php' => 'class Mine extends \Acme\Pkg\A {}']);
        $c = 'Acme\\Pkg\\Model\\Item';
        $m = static fn (string $name, array $params, ?string $return = null): array => ['php-api', "method:$c::$name", S::method($params, $return)];
        $classes = [['php-api', "class:$c", S::klass()], ['php-api', 'class:Acme\\Pkg\\A', S::klass()]];
        $f = $this->check($ext, [...$classes,
            $m('__construct', [S::param('a', 'Acme\\Pkg\\A')]), $m('copy', [S::param('from'), S::param('target', 'Acme\\Pkg\\A', 'null')]),
            $m('write', [S::param('record', 'array')], 'void'), $m('enabled', []), $m('done', [S::param('m', 'Acme\\Ext\\Model\\Mine')]),
        ], [...$classes,
            $m('__construct', [S::param('a', '?Acme\\Pkg\\A')]), $m('copy', [S::param('from'), S::param('target', '?Acme\\Pkg\\A', 'null')]),
            $m('write', [S::param('record', 'Acme\\Pkg\\A')], 'void'), $m('enabled', [], 'bool'), $m('fresh', [S::param('x')]), $m('done', [S::param('m', 'Acme\\Ext\\Model\\Mine')], 'Acme\\Pkg\\A'),
        ]);
        $at = 'src/Model/Own.php:2';
        self::assertSame('additive', $f["method:$c::__construct $at"][0], 'what the own constructor passes on is still accepted');
        self::assertSame(['additive', "the override fits $c::copy of the new version"], $f["method:$c::copy $at"], 'the same type, written differently');
        self::assertSame(['breaking', "PHP refuses the override: in the new version, parameter \$record is Acme\\Pkg\\A, not array ($c::write)"], $f["method:$c::write $at"]);
        self::assertSame(['breaking', "PHP refuses the override: in the new version, it returns bool, not untyped ($c::enabled)"], $f["method:$c::enabled $at"]);
        self::assertSame('breaking', $f["method:$c::fresh $at"][0], 'a new method with the name of an own one');
        self::assertSame('additive', $f["method:$c::done $at"][0], 'an own class that extends the new return type');
    }

    public function testInterfaceMethodTheExtensionHasAlready(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own implements \Acme\Pkg\Api { public function a() {} public function b(int $x) {} }']);
        $i = ['php-api', 'class:Acme\\Pkg\\Api', S::klass([], 'interface')];
        $m = static fn (string $n): array => ['php-api', "method:Acme\\Pkg\\Api::$n", S::method([], null)];
        $f = $this->check($ext, [$i], [$i, $m('a'), $m('b'), $m('c')]);
        self::assertSame(['additive', 'breaking', 'breaking'], array_map(static fn (string $n): string => $f["method:Acme\\Pkg\\Api::$n src/Model/Own.php:2"][0], ['a', 'b', 'c']));
    }

    public function testPlugins(): void
    {
        $ext = $this->extension(['Plugin/P.php' => 'class P {
            public function beforeHidden($s) {}
            public function beforeFewer($s, $a, $b) {}
            public function beforeSame($s, $a) {}
            public function beforeNarrow($s, string $a) {}
            public function afterPassed($s, $result) { return $result; }
            public function afterNothing($s) { return null; }
        }', 'etc/di.xml' => '<config><type name="Acme\Pkg\Model\Item"><plugin name="p" type="Acme\Ext\Plugin\P"/></type></config>']);
        $c = 'Acme\\Pkg\\Model\\Item';
        $class = ['php-api', "class:$c", S::klass()];
        $m = static fn (string $name, array $params = [], ?string $return = null, string $v = 'public'): array => ['php-api', "method:$c::$name", S::method($params, $return, $v)];
        $f = $this->check($ext,
            [$class, $m('hidden'), $m('fewer', [S::param('a'), S::param('b')]), $m('same', [S::param('a', 'array')]), $m('narrow', [S::param('a', 'string')]), $m('passed'), $m('nothing')],
            [$class, $m('hidden', v: 'protected'), $m('fewer', [S::param('a')]), $m('same', [S::param('a', 'Acme\\X')]), $m('narrow', [S::param('a', '?string')]), $m('passed', [], 'bool'), $m('nothing', [], 'bool')]);
        $rated = [];
        foreach ($f as $key => $r) {
            $rated[explode(' ', substr($key, strlen("method:$c::")))[0]] = $r[0];
        }
        ksort($rated);
        self::assertSame(['fewer' => 'breaking', 'hidden' => 'breaking', 'narrow' => 'possibly-breaking', 'nothing' => 'possibly-breaking', 'passed' => 'additive', 'same' => 'additive'], $rated);
    }

    public function testClassRenamedInCaseOnly(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own implements \Acme\Pkg\WalkLog {}']);
        $f = $this->check($ext, [['php-api', 'class:Acme\\Pkg\\WalkLog', S::klass([], 'interface')]], [['php-api', 'class:Acme\\Pkg\\Walklog', S::klass([], 'interface')]]);
        self::assertSame(['class:Acme\\Pkg\\WalkLog src/Model/Own.php:2' => ['breaking', 'now named Acme\\Pkg\\Walklog: only the case differs, but the class is loaded from a file of that name']], $f);
    }

    public function testLayoutElements(): void
    {
        $ext = $this->extension(['view/frontend/layout/acme_page_index.xml' => '<page><body>
            <referenceContainer name="moved"/>
            <referenceContainer name="gone"/>
            <referenceContainer name="noted"/>
            <referenceContainer name="content"/>
            <referenceContainer name="elsewhere"/>
        </body></page>']);
        $el = static fn (string $key): array => ['layout', "element:$key", self::EL + ['arguments' => new Obj()]];
        $f = $this->check($ext, [$el('frontend/default/container:moved'), $el('frontend/default/container:gone'), $el('frontend/default/referenceContainer:noted'),
            $el('adminhtml/default/block:content'), $el('frontend/other_page_view/block:content'), $el('frontend/default/container:elsewhere')],
            [], [S::make('1.0.0', [$el('base/default/container:moved'), $el('frontend/other_page_view/container:elsewhere')], package: 'acme/base')]);
        $rated = [];
        foreach ($f as $key => $r) {
            $rated[explode(' ', substr($key, 8))[0]] = $r;
        }
        self::assertSame(['additive', 'still there, acme/base declares it in default'], $rated['frontend/default/container:moved']);
        self::assertSame('breaking', $rated['frontend/default/container:gone'][0]);
        self::assertSame('additive', $rated['frontend/default/referenceContainer:noted'][0], 'a reference declares nothing');
        self::assertSame('additive', $rated['adminhtml/default/block:content'][0], 'another area');
        self::assertSame('additive', $rated['frontend/other_page_view/block:content'][0], 'another page');
        self::assertSame('possibly-breaking', $rated['frontend/default/container:elsewhere'][0], 'no longer on every page');
    }

    public function testMagewireEventsAndMajor(): void
    {
        $ext = $this->extension(['Magewire/Own.php' => 'class Own extends \Magewirephp\Magewire\Component { protected $listeners = ["kept" => "a", "other" => "a", "gone" => "a"]; }',
            'Plugin/P.php' => 'class P { public function afterRun($s) {} }', 'etc/di.xml' => '<config><type name="Acme\Pkg\Cart"><plugin name="p" type="Acme\Ext\Plugin\P"/></type></config>']);
        $class = ['php-api', 'class:Acme\\Pkg\\Cart', S::klass()];
        $component = static fn (int $major): array => ['magewire', 'component:Acme\\Pkg\\Cart', ['magewire_major' => $major]];
        $out = static fn (string $key): array => ['magewire', "out:Acme\\Pkg\\$key", []];
        $f = $this->check($ext, [$class, $component(1), $out('Cart@emit:kept'), $out('Cart@emit:other'), $out('Cart@emit:gone')], [$class, $component(3), $out('Cart@dispatch:kept'), $out('List@dispatch:other')]);
        $rated = [];
        foreach ($f as $key => $r) {
            $rated[explode(' ', $key)[0]] = $r;
        }
        self::assertSame(['additive', 'the event is still sent, now with dispatch()'], $rated['out:Acme\\Pkg\\Cart@emit:kept']);
        self::assertSame('possibly-breaking', $rated['out:Acme\\Pkg\\Cart@emit:other'][0]);
        self::assertSame('breaking', $rated['out:Acme\\Pkg\\Cart@emit:gone'][0]);
        self::assertSame('additive', $rated['component:Acme\\Pkg\\Cart'][0], 'a new major alone');
    }

    public function testPropertyTypes(): void
    {
        $ext = $this->extension(['Model/Base.php' => 'class Base { protected $inherited; private $hidden;
            public function __construct(\Acme\Pkg\A $inherited, \Acme\Pkg\A $h) { $this->inherited = $inherited; $this->hidden = $h; } }',
            'Model/Own.php' => 'use Acme\Pkg\B; class Own extends Base {
            private $assigned;
            /** @var B */
            private $documented;
            private $unknown;
            public function run() { $this->assigned->a(); $this->documented->b(); $this->promoted->c(); $this->inherited->d(); $this->hidden->e(); $this->unknown->f(); }
            public function __construct(\Acme\Pkg\A $given, private \Acme\Pkg\C $promoted, $unknown) { $this->assigned = $given; $this->unknown = $unknown; }
        }']);
        $calls = [];
        foreach ((new PhpUsages())->extract($ext) as $r) {
            if ($r->how === 'instance-call') {
                $calls[] = $r->target;
            }
        }
        sort($calls);
        self::assertSame(['Acme\\Pkg\\A::a', 'Acme\\Pkg\\A::d', 'Acme\\Pkg\\B::b', 'Acme\\Pkg\\C::c'], $calls);
    }

    /** PHP in templates: view models, `@var` variables, and what they return. */
    public function testTemplates(): void
    {
        $ext = $this->extension(['view/frontend/templates/a.phtml' => <<<'T'
            use Acme\Pkg\Icons;
            use Hyva\Theme\Model\ViewModelRegistry;
            /** @var ViewModelRegistry $viewModels */
            /** @var \Acme\Pkg\Block $block */
            $icons = $viewModels->require(Icons::class);
            ?>
            <a class="x"><?= $icons->draw('a') ?></a><?= $block->getTitle() ?>
            <?php if ($block->isOn()): ?><b><?= Icons::SIZE ?></b><?php endif ?>
            T]);
        $uses = [];
        foreach ((new PhpUsages())->extract($ext) as $r) {
            $uses[] = "$r->how $r->target $r->line";
        }
        foreach (['class-ref Acme\Pkg\Icons 6', 'instance-call Acme\Pkg\Icons::draw 8', 'instance-call Acme\Pkg\Block::getTitle 8', 'instance-call Acme\Pkg\Block::isOn 9', 'const Acme\Pkg\Icons::SIZE 9'] as $use) {
            self::assertContains($use, $uses);
        }
    }

    /** A template that moved to view/base keeps its name; one that is gone, or is only left in another area, does not. */
    public function testTemplateMovedToBase(): void
    {
        $ext = $this->extension(['view/frontend/layout/default.xml' => '<page><body>
            <block name="a" template="Acme_Pkg::moved.phtml"/>
            <block name="b" template="Acme_Pkg::gone.phtml"/>
            <block name="c" template="Acme_Pkg::admin.phtml"/>
        </body></page>']);
        $a = ['calls' => [], 'child_html' => [], 'content_hash' => '0000000000000000', 'context_variables' => [], 'view_models' => [], 'wire' => []];
        $t = static fn (string ...$names): array => array_map(static fn (string $n): array => ['templates', "template:$n", $a], $names);
        $found = $this->check($ext, $t('frontend/Acme_Pkg::admin.phtml', 'frontend/Acme_Pkg::gone.phtml', 'frontend/Acme_Pkg::moved.phtml'),
            $t('adminhtml/Acme_Pkg::admin.phtml', 'base/Acme_Pkg::moved.phtml'));
        $file = 'src/view/frontend/layout/default.xml';
        self::assertSame(['additive', 'still there, now in view/base'], $found["template:frontend/Acme_Pkg::moved.phtml $file:3"]);
        self::assertSame('breaking', $found["template:frontend/Acme_Pkg::gone.phtml $file:4"][0]);
        self::assertSame('breaking', $found["template:frontend/Acme_Pkg::admin.phtml $file:5"][0]);
    }

    public function testImplicitlyNullableParameters(): void
    {
        $ext = $this->extension(['Model/Own.php' => 'class Own {
            public function bad(array $a = null) {}
            public function good(?array $a = null, array|null $b = null, mixed $c = null, $d = null, int $e = 1) {}
        }']);
        $found = static fn (?string $php): array => array_map(static fn ($f): string => "$f->severity $f->file:$f->line", NullableParameters::find($ext, $php, 'Release 9'));
        self::assertSame(['breaking src/Model/Own.php:3'], $found('~8.4.0||~8.5.0'));
        self::assertSame(['possibly-breaking src/Model/Own.php:3'], $found('~8.3.0||~8.4.0'));
        self::assertSame([], $found('~8.2.0||~8.3.0'));
        self::assertSame([], $found(null));
    }

    /** @param array<string, string> $files path below src => code; PHP without its opening lines */
    private function extension(array $files): ExtractionContext
    {
        $this->folder = sys_get_temp_dir() . '/code-surface-' . bin2hex(random_bytes(6));
        foreach ($files + ['registration.php' => 'use Magento\Framework\Component\ComponentRegistrar; ComponentRegistrar::register(ComponentRegistrar::MODULE, \'Acme_Ext\', __DIR__);', 'etc/module.xml' => '<config><module name="Acme_Ext"/></config>'] as $path => $code) {
            @mkdir(dirname("$this->folder/src/$path"), 0777, true);
            $namespace = str_contains($path, '/') ? ' namespace Acme\Ext\\' . strtr(dirname($path), '/', '\\') . ';' : '';
            file_put_contents("$this->folder/src/$path", str_ends_with($path, '.php') ? "<?php$namespace\n$code" : (str_ends_with($path, '.phtml') ? "<?php\n$code" : "<?xml version=\"1.0\"?>\n$code"));
        }
        file_put_contents("$this->folder/composer.json", '{"name": "acme/ext", "autoload": {"files": ["src/registration.php"], "psr-4": {"Acme\\\\Ext\\\\": "src/"}}}');
        return ExtensionTree::context($this->folder);
    }

    /**
     * @param list<array<mixed>> $old items of the package's from-version
     * @param list<array<mixed>> $new items of its to-version
     * @param list<string> $others to-versions of other packages of the check
     * @return array<string, array{0: string, 1: ?string}> key and place => severity and reason
     */
    private function check(ExtractionContext $ext, array $old, array $new, array $others = []): array
    {
        [$from, $to] = [S::make('1.0.0', $old), S::make('2.0.0', $new)];
        $index = new NewVersion();
        foreach ([$to, ...$others] as $json) {
            $index->add($json);
        }
        $index->addOwn($ext->service(ClassIndex::class));
        $raws = [...(new PhpUsages())->extract($ext), ...(new XmlUsages())->extract($ext)];
        $out = [];
        foreach ((new Checker())->check('acme/demo', $raws, $from, $to, (new Differ(RuleBook::default()))->diff($from, $to)->encode(), null, $index)['findings'] as $f) {
            $out["{$f->item['key']} {$f->usage->file}:{$f->usage->line}"] = [$f->severity(), $f->ratedReason];
        }
        return $out;
    }
}
