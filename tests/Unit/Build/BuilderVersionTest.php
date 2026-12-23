<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Build;

use CodeSurface\Build\BuilderVersion;
use CodeSurface\Extractor\DefaultExtractors;
use CodeSurface\Snapshot\Kind;
use PHPUnit\Framework\TestCase;

final class BuilderVersionTest extends TestCase
{
    public function testRegisteredExtractorsMatchTheCurrentBuilderVersion(): void
    {
        $registered = DefaultExtractors::registry()->versions();
        BuilderVersion::assertConsistent($registered, BuilderVersion::map());
        self::assertSame(Kind::ids(), array_keys($registered), 'one extractor per kind');
    }

    public function testMismatchNamesTheExtractor(): void
    {
        $this->expectExceptionMessage('php-api (builder 1 expects 1, registered 2)');
        BuilderVersion::assertConsistent(['php-api' => 2, 'di' => 1], [1 => ['php-api' => 1, 'di' => 1]], 1);
    }

    public function testMissingEntry(): void
    {
        $this->expectExceptionMessage('no entry for builder version 9');
        BuilderVersion::assertConsistent([], [1 => []], 9);
    }
}
