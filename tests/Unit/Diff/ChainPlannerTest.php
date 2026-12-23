<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Diff;

use CodeSurface\Diff\ChainPlanner;
use PHPUnit\Framework\TestCase;

final class ChainPlannerTest extends TestCase
{
    private const TAGS = ['3.0.3', '1.3.16', '3.0.0', '3.0.0.1', '3.0.1', '3.0.1.1', '3.0.2', '1.3.17', '1.4.0-beta1', '1.4.0-beta2', '3.0.0-beta1', '1.3.1000-beta1', '1.3.15.1', '1.3.15'];

    public function testStableLineWithSecurityTagsInPlace(): void
    {
        $p = new ChainPlanner([]);
        self::assertSame([['3.0.0', '3.0.0.1'], ['3.0.0.1', '3.0.1'], ['3.0.1', '3.0.1.1'], ['3.0.1.1', '3.0.2'], ['3.0.2', '3.0.3']], $p->plan('x', self::TAGS, '3.0'));
        self::assertSame([['1.3.15', '1.3.15.1'], ['1.3.15.1', '1.3.16'], ['1.3.16', '1.3.17']], $p->plan('x', self::TAGS, '1.3'));
    }

    public function testPreReleaseSeriesAndPairs(): void
    {
        $p = new ChainPlanner(['x' => [['1.3.16', '3.0.0'], ['1.3.17', '9.9.9']]]);
        self::assertSame([['1.4.0-beta1', '1.4.0-beta2']], $p->plan('x', self::TAGS, '1.4.0-beta'));
        self::assertSame([], $p->plan('x', self::TAGS, '1.3.1000-beta'));
        self::assertSame([['1.3.16', '3.0.0']], $p->plan('x', self::TAGS, 'pairs'), 'pairs whose tags do not exist are skipped');
        self::assertSame(['1.3', '1.3.1000-beta', '1.4.0-beta', '3.0.0-beta', '3.0'], ChainPlanner::lines(self::TAGS));
    }

    public function testRealPairsConfigLoads(): void
    {
        $p = ChainPlanner::load();
        self::assertSame([['3.7.2', '3.8.0']], $p->plan('magewirephp/magewire', ['3.7.2', '3.8.0'], 'pairs'));
    }
}
