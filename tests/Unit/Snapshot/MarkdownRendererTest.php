<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Snapshot;

use CodeSurface\Snapshot\MarkdownRenderer;
use CodeSurface\Snapshot\SnapshotWriter;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\ContractSnapshot;
use PHPUnit\Framework\TestCase;

final class MarkdownRendererTest extends TestCase
{
    private const DIR = __DIR__ . '/../../fixtures/contract';

    public function testContractSnapshotRendersToGolden(): void
    {
        $md = (new MarkdownRenderer())->render(json_decode((string) file_get_contents(self::DIR . '/surface.json'), false));
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::DIR . '/surface.md', $md);
        }
        self::assertSame(file_get_contents(self::DIR . '/surface.md'), $md);
        self::assertStringEndsWith("\n", $md);
        self::assertStringNotContainsString("\r", $md);
    }

    public function testTruncationPerItemType(): void
    {
        $s = json_decode((string) file_get_contents(self::DIR . '/surface.json'), false);
        $template = null;
        foreach ($s->items as $i) {
            if ($i->kind === 'di' && str_starts_with($i->key, 'preference:')) {
                $template = $i;
            }
        }
        for ($n = 0; $n < 30; $n++) {
            $c = clone $template;
            $c->key = sprintf('preference:global/Acme\\T%03d', $n);
            $s->items[] = $c;
        }
        $md = (new MarkdownRenderer(10))->render($s);
        self::assertStringContainsString('### preference (31)', $md);
        self::assertStringContainsString('- … 21 more, see surface.json', $md);
    }

    public function testWriterWritesBothFiles(): void
    {
        [$header, $items] = ContractSnapshot::parts();
        $dir = sys_get_temp_dir() . '/code-surface-md-' . bin2hex(random_bytes(4));
        try {
            $paths = (new SnapshotWriter(renderer: new MarkdownRenderer()))->write($dir, $header, $items);
            self::assertFileEquals(self::DIR . '/surface.json', $paths['json']);
            self::assertFileEquals(self::DIR . '/surface.md', (string) $paths['md']);
        } finally {
            Paths::removeDir($dir);
        }
    }
}
