<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Version;

use CodeSurface\Check\RangeResolver;
use CodeSurface\Source\CloneTags;
use CodeSurface\Version\ShortVersion;
use CodeSurface\Version\VersionOrder;
use PHPUnit\Framework\TestCase;

/**
 * Some packages publish four-part tags (1.1.29.1, .2, .3): patch releases on top of 1.1.29, each adding commits
 * (shop-gautocomplete, 2026-12-19). They belong to their major.minor line, sort after the base release, and are the
 * newest release of the line when present: a range start of 1.1.29.3 is intended.
 */
final class FourPartTagsTest extends TestCase
{
    private const TAGS = ['1.1.28', '1.1.28.3', '1.1.29', '1.1.29.1', '1.1.29.2', '1.1.29.3', '1.3.17', '1.3.0.1', '3.0.0.1', '3.0.2', '3.0.3-beta1'];

    public function testOrderLinesAndStability(): void
    {
        self::assertSame(['1.1.28', '1.1.28.3', '1.1.29', '1.1.29.1', '1.1.29.2', '1.1.29.3', '1.3.0.1', '1.3.17', '3.0.0.1', '3.0.2'], CloneTags::stable(self::TAGS));
        self::assertSame('1.1', VersionOrder::line('1.1.29.3'));
        self::assertSame(['1.1.29.3', '1.1 resolved to 1.1.29.3 (newest 1.1.x tag)'], ShortVersion::resolve('1.1', self::TAGS));
        self::assertSame(['1.1.29', null], ShortVersion::resolve('1.1.29', self::TAGS), 'an exact tag stays as given');
    }

    public function testRangeStartsAtTheNewestReleaseOfTheLowestLine(): void
    {
        $resolver = new RangeResolver(static fn (): array => self::TAGS, static fn (): array => []);
        $r = $resolver->range('hyva-themes/magento2-hyva-checkout', '^1.1 || ^3.0');
        self::assertSame(['1.1.29.3', '3.0.2'], [$r?->from, $r?->to]);
        self::assertStringStartsWith('from: newest 1.1.x allowed by', (string) $r?->reason);
        $r = $resolver->range('hyva-themes/magento2-hyva-checkout', '^1.3 || ^3.0');
        self::assertSame(['1.3.17', '3.0.2'], [$r?->from, $r?->to], '1.3.0.1 is older than 1.3.17');
    }
}
