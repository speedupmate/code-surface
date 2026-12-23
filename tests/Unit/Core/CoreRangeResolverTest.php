<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Core;

use CodeSurface\Core\CoreRangeResolver;
use CodeSurface\Core\CoreVersions;
use CodeSurface\Core\MirrorClient;
use PHPUnit\Framework\TestCase;

/** Installed -> newest release of its line (security releases included), any 2.4.x, clear errors. */
final class CoreRangeResolverTest extends TestCase
{
    private static function versions(): CoreVersions
    {
        $list = array_map(static fn (string $v): array => ['version' => $v], ['2.4.6', '2.4.6-p13', '2.4.7-beta1', '2.4.7', '2.4.7-p1', '2.4.7-p2', '2.4.7-p10', '2.4.8', '2.4.8-p5', '2.4.9']);
        $body = json_encode(['packages' => ['magento/product-community-edition' => $list]]);
        return new CoreVersions(new MirrorClient('https://m.test', null, 5, static fn () => [200, $body]));
    }

    public function testDefaultsAndOverrides(): void
    {
        $r = (new CoreRangeResolver(self::versions(), '2.4.7'))->resolve();
        self::assertSame(['2.4.7', '2.4.7-p10'], [$r->from, $r->to], '-p10 sorts after -p2');
        self::assertStringContainsString('installed 2.4.7 -> 2.4.7-p10 (forward: newest release of the 2.4.7 line', $r->reason);
        self::assertSame('forward', $r->direction);
        // On the newest release of its line, the default looks back at the upgrade that led here
        $r = (new CoreRangeResolver(self::versions(), '2.4.9'))->resolve();
        self::assertSame(['2.4.8-p5', '2.4.9', 'backward'], [$r->from, $r->to, $r->direction]);
        self::assertSame('2.4.8-p5 -> installed 2.4.9 (backward: 2.4.9 is the newest release of the 2.4.9 line, so the range is the upgrade from the newest release of the previous line, 2.4.8)', $r->reason);
        $r = (new CoreRangeResolver(self::versions(), '2.4.8-p5'))->resolve();
        self::assertSame(['2.4.7-p10', '2.4.8-p5', 'backward'], [$r->from, $r->to, $r->direction], 'newest of its line though 2.4.9 exists: backward, by the rule'); 
        $r = (new CoreRangeResolver(self::versions(), '2.4.6'))->resolve();
        self::assertSame('2.4.6-p13', $r->to, 'no line is hard-coded');
        $r = (new CoreRangeResolver(self::versions(), '2.4.8'))->resolve(null, '2.4');
        self::assertSame(['2.4.8', '2.4.9'], [$r->from, $r->to], 'short core_to: newest 2.4.x');
        $r = (new CoreRangeResolver(self::versions(), '2.4.9'))->resolve('2.4.8');
        self::assertSame(['2.4.8', '2.4.9'], [$r->from, $r->to], 'core_from in an older line ends at the installed release');
        self::assertStringContainsString('(the installed release, in a later line than core_from)', $r->reason);
        $r = (new CoreRangeResolver(self::versions(), '2.4.7-p2'))->resolve('2.4.7');
        self::assertSame('2.4.7-p10', $r->to, 'same line as the installed release: newest release of the line');
        $r = (new CoreRangeResolver(self::versions(), '2.4.7'))->resolve('2.4.8');
        self::assertSame('2.4.8-p5', $r->to, 'installed release older than core_from: newest release of core_from\'s line');
        $r = (new CoreRangeResolver(self::versions(), '2.4.9'))->resolve('2.4.7-p2', '2.4.8');
        self::assertSame(['2.4.7-p2', '2.4.8'], [$r->from, $r->to]);
        self::assertStringStartsWith('core_from 2.4.7-p2 -> 2.4.8', $r->reason);
        self::assertSame('override', $r->direction);
    }

    public function testErrors(): void
    {
        foreach ([
            ['2.4.6-p13', null, null, '2.4.6-p13 is the newest release of the 2.4.6 line; give core_to, e.g. 2.4.7-p10 (next line)'],
            ['2.4.9', '2.4.9', null, 'Empty core range 2.4.9..2.4.9: 2.4.9 is the newest release of the 2.4.9 line; no newer release exists in the core source'],
            ['2.4.9', '2.4.9', '2.4.8', 'core_from must be older than core_to'],
            ['2.4.9', null, '2.5.0', 'core_to=2.5.0 is not a Magento release'],
            [null, null, null, 'installed Magento version is unknown'],
        ] as [$installed, $from, $to, $msg]) {
            try {
                (new CoreRangeResolver(self::versions(), $installed))->resolve($from, $to);
                self::fail("must fail: $msg");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString($msg, $e->getMessage());
            }
        }
    }
}
