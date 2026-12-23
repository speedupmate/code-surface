<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Version;

use CodeSurface\Version\ShortVersion;
use PHPUnit\Framework\TestCase;

final class ShortVersionTest extends TestCase
{
    private const TAGS = ['1.3.9', '1.3.10', '1.3.17', '1.3.18-beta', '1.4.0-beta6', '3.0.0', '3.0.3', '3.1.0-rc1', '13.0.1'];

    public function testResolve(): void
    {
        self::assertSame(['1.3.17', '1.3 resolved to 1.3.17 (newest 1.3.x tag)'], ShortVersion::resolve('1.3', self::TAGS));
        self::assertSame('3.0.3', ShortVersion::resolve('3.0', self::TAGS)[0]);
        self::assertSame('3.0.3', ShortVersion::resolve('3', self::TAGS)[0], 'pre-releases are skipped');
        self::assertSame('1.3.17', ShortVersion::resolve('1', self::TAGS)[0], '"1" does not match 13.x');
        self::assertSame(['3.0.0', null], ShortVersion::resolve('3.0.0', self::TAGS), 'exact tags pass unchanged');
        self::assertSame(['9.9.9', null], ShortVersion::resolve('9.9.9', self::TAGS), 'full versions are left for the caller');
        self::assertFalse(ShortVersion::isShort('1.3.0'));
    }

    public function testNoMatch(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ShortVersion::resolve('1.4', self::TAGS);
    }
}
