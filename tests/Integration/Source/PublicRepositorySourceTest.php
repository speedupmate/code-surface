<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Integration\Source;

use CodeSurface\Package\PackageConfig;
use CodeSurface\Source\PublicRepositorySource;
use CodeSurface\Source\SourceResolver;
use CodeSurface\Tests\Support\SyntheticPackage;
use PHPUnit\Framework\TestCase;

final class PublicRepositorySourceTest extends TestCase
{
    public function testCloneArchiveAndCleanup(): void
    {
        $repo = SyntheticPackage::create();
        // a private temp root: a concurrent tool run (e.g. the MCP server) also uses the shared temp folder
        $temp = sys_get_temp_dir() . '/code-surface-pubtmp-' . bin2hex(random_bytes(4));
        mkdir($temp, 0777, true);
        try {
            $src = new PublicRepositorySource('file://' . $repo->path, null, $temp);
            self::assertSame(['1.0.0', '1.1.0'], $src->tags());
            $v = $src->materialise('acme/synthetic', '1.1.0');
            self::assertSame('git-archive-public', $v->sourceBlock()->values['type']);
            self::assertFileExists($v->root . '/src/Model/Thing.php');
            $v->release();
            $src->close();
            self::assertSame([], array_values(array_diff(scandir($temp) ?: [], ['.', '..'])), 'no temp folder left');
        } finally {
            $repo->remove();
            \CodeSurface\Support\Paths::removeDir($temp);
        }
    }

    public function testResolverFallsBackToPublicUrl(): void
    {
        $repo = SyntheticPackage::create();
        try {
            $config = new PackageConfig(['default_excludes' => [], 'packages' => ['acme/synthetic' => ['public_url' => 'file://' . $repo->path]]]);
            $source = (new SourceResolver(null, $config, null))->for('acme/synthetic');
            self::assertInstanceOf(PublicRepositorySource::class, $source);
            $source->close();
        } finally {
            $repo->remove();
        }
    }

}
