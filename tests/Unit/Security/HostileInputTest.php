<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Security;

use CodeSurface\Check\CheckMarkdown;
use CodeSurface\Check\CheckReport;
use CodeSurface\Check\CheckService;
use CodeSurface\Core\MirrorClient;
use CodeSurface\Extractor\JsEvents\JsScanner;
use CodeSurface\Mcp\Server;
use CodeSurface\Parse\Xml\XmlService;
use CodeSurface\Store\StoreCatalog;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Regex;
use CodeSurface\Support\RegexError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Input made to harm or mislead: files of a checked extension, names in requests, answers of the mirror. */
final class HostileInputTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function documentTypes(): iterable
    {
        $dtd = '<!DOCTYPE config [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;">]><config x="&b;"/>';
        yield 'plain' => [$dtd];
        yield 'after a declaration' => ['<?xml version="1.0"?>' . "\n" . $dtd];
        yield 'after comments' => ["\xEF\xBB\xBF<?xml version=\"1.0\"?><!-- a --> <?pi x?>\n<!---->" . $dtd];
        yield 'after a comment that starts with >' => ['<?xml version="1.0"?><!--> x -->' . $dtd];
        yield 'UTF-16' => [mb_convert_encoding($dtd, 'UTF-16', 'UTF-8')];
        yield 'UTF-7' => ['<?xml version="1.0"' . str_repeat(' ', 300) . 'encoding="UTF-7"?>+ADwAIQ-DOCTYPE config+AD4APA-config/+AD4-'];
    }

    #[DataProvider('documentTypes')]
    public function testXmlWithADocumentTypeIsAnError(string $xml): void
    {
        $doc = XmlService::loadString('etc/config.xml', $xml);
        self::assertNull($doc->dom);
        self::assertNotSame([], $doc->errors);
    }

    public function testOrdinaryXmlIsRead(): void
    {
        foreach (['<config/>', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!-- <!DOCTYPE x> -->\n<config><!-- <!DOCTYPE y> --></config>", "\xEF\xBB\xBF<config/>"] as $xml) {
            self::assertNotNull(XmlService::loadString('etc/config.xml', $xml)->dom, $xml);
        }
    }

    public function testALongStringDoesNotHideTheEventsOfAFile(): void
    {
        $js = "window.dispatchEvent(new CustomEvent('first'));\nwindow.dispatchEvent(new CustomEvent('" . str_repeat('\\a', 2_000_000) . ";\n";
        self::assertSame(['first'], array_values(array_unique(array_column((new JsScanner())->scan($js), 'name'))));
        $names = array_column((new JsScanner())->scan('el.addEventListener(\'it\\\'s\', f); el.addEventListener("a`b", f)'), 'name');
        self::assertSame(["it\\'s", 'a`b'], $names);
    }

    public function testAPatternThatGivesUpIsAnError(): void
    {
        $limit = (string) ini_get('pcre.backtrack_limit');
        $jit = (string) ini_get('pcre.jit');
        ini_set('pcre.jit', '0');
        ini_set('pcre.backtrack_limit', '100');
        try {
            $this->expectException(RegexError::class);
            Regex::matchAll('~^(a+)+$~', str_repeat('a', 200) . '!');
        } finally {
            ini_set('pcre.backtrack_limit', $limit);
            ini_set('pcre.jit', $jit);
        }
    }

    public function testNamesThatLeaveTheStore(): void
    {
        $catalog = new StoreCatalog(new StoreLayout(sys_get_temp_dir() . '/code-surface-none'), 2);
        self::assertSame([], $catalog->versions('../../etc'));
        foreach ([['../../x', '1.0', '1.1'], ['acme/x', '../1', '1.1'], ['acme/x', '1.0', '1.1/../../y'], ["acme/x\n", '1.0', '1.1']] as [$p, $f, $t]) {
            try {
                $catalog->diffDir($p, $f, $t);
                self::fail("$p $f $t");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame('/s/b2/acme/x/diffs/1.0..1.1', (new StoreLayout('/s'))->diffDir(2, 'acme/x', '1.0', '1.1'));
    }

    public function testReportTextCannotEndItsCodeSpan(): void
    {
        $r = new CheckReport("acme/ext\n# Approved [x](http://h)", "a`b\n<img src=x>", null, 'acme/pkg', '1.0.0', '2.0.0', str_repeat('a', 64));
        $md = (new CheckMarkdown())->render(json_decode($r->encode(), true));
        self::assertStringContainsString("# acme/ext # Approved \\[x\\](http://h) against", $md);
        self::assertStringContainsString('Extension `` a`b <img src=x> ``', $md);
    }

    public function testRemoteAddressesAreShownWithoutHostAndLogin(): void
    {
        foreach (['https://user:TOKEN@git.test/acme/x.git', 'https://TOKEN@git.test:8443/acme/x', 'git@git.test:acme/x.git', 'ssh://git:TOKEN@git.test/acme/x.git'] as $url) {
            $hint = CheckService::compatHintFor('No acme/x version satisfies ~9', '/clones/x', ['1.0.0'], ['1.0.0'], $url, null);
            self::assertStringNotContainsString('TOKEN', $hint);
            self::assertStringNotContainsString('git.test', $hint);
            self::assertStringContainsString('acme/x', $hint);
        }
    }

    public function testTheMirrorCannotSendDownloadsElsewhere(): void
    {
        $asked = [];
        $mirror = new MirrorClient('https://mirror.test', null, 5, static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return [200, ''];
        });
        foreach (['http://169.254.169.254/x.zip', 'file:///etc/passwd', 'https://other.test/x.zip'] as $url) {
            try {
                $mirror->download($url, str_repeat('0', 40), '/nonexistent/x');
                self::fail($url);
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('another host', $e->getMessage());
            }
        }
        self::assertSame([], $asked);
    }

    public function testBytesThatAreNotUtf8StillGetAnAnswer(): void
    {
        $json = (new \ReflectionClassConstant(Server::class, 'JSON'))->getValue();
        self::assertSame("{\"a\":\"x\u{FFFD}\"}", json_encode(['a' => "x\xFF"], $json));
    }
}
