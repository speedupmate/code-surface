<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Version;

use CodeSurface\Source\ReleaseOrder;
use PHPUnit\Framework\TestCase;

final class ReleaseOrderTest extends TestCase
{
    public function testPatchReleasesStayOnTheirLine(): void
    {
        self::assertSame(
            ['2.4.6' => null, '2.4.7' => '2.4.6', '2.4.8' => '2.4.7', '2.4.6-p1' => '2.4.6', '2.4.7-p1' => '2.4.7', '2.4.7-p2' => '2.4.7-p1', '2.4.7-p10' => '2.4.7-p2'],
            ReleaseOrder::parents(['2.4.8', '2.4.7-p10', '2.4.7-p2', '2.4.7', '2.4.7-p1', '2.4.6-p1', '2.4.6']),
        );
    }

    public function testAReleaseFollowsTheHighestLowerVersionThatWasOut(): void
    {
        $parents = ReleaseOrder::parents(
            ['1.3.14', '1.3.14.1', '1.3.15', '1.3.16', '3.0.0', '3.0.0.1', '3.0.1'],
            ['1.3.14' => 100, '1.3.15' => 200, '3.0.0' => 300, '3.0.0.1' => 300, '1.3.14.1' => 350, '1.3.16' => 400, '3.0.1' => 500],
        );
        self::assertSame('1.3.15', $parents['3.0.0'], '1.3.16 is younger');
        self::assertSame('1.3.15', $parents['1.3.16']);
        self::assertSame('1.3.14', $parents['1.3.15'], 'the later fix of 1.3.14 is not in 1.3.15');
        self::assertSame('1.3.14', $parents['1.3.14.1']);
        self::assertSame('3.0.0', $parents['3.0.0.1'], 'same day: by version');
        self::assertSame('3.0.0.1', $parents['3.0.1']);
    }

    public function testWithoutDatesTheVersionDecides(): void
    {
        self::assertSame(['1.0.0' => null, '1.3.17' => '1.0.0', '3.0.0' => '1.3.17'], ReleaseOrder::parents(['3.0.0', '1.0.0', '1.3.17']));
        self::assertSame('1.3.17', ReleaseOrder::parents(['1.3.17', '3.0.0'], ['3.0.0' => 5])['3.0.0'], 'one date is not enough');
    }

    public function testPatchReleaseWithoutItsReleaseStartsALine(): void
    {
        self::assertSame(['2.4.6' => null, '2.4.7-p1' => null, '2.4.7-p2' => '2.4.7-p1'], ReleaseOrder::parents(['2.4.6', '2.4.7-p2', '2.4.7-p1']));
    }
}
