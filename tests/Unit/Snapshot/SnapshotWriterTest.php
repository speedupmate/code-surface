<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Unit\Snapshot;

use CodeSurface\Snapshot\ExtractorRef;
use CodeSurface\Snapshot\InvalidItem;
use CodeSurface\Snapshot\Item;
use CodeSurface\Snapshot\Kind;
use CodeSurface\Snapshot\SnapshotExists;
use CodeSurface\Snapshot\SnapshotWriter;
use CodeSurface\Snapshot\SourceLocation;
use CodeSurface\Store\StoreLayout;
use CodeSurface\Support\Paths;
use CodeSurface\Tests\Support\ContractSnapshot;
use PHPUnit\Framework\TestCase;

final class SnapshotWriterTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/contract/surface.json';
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/code-surface-writer-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        Paths::removeDir($this->dir);
    }

    public function testHeaderAndItemsMatchGolden(): void
    {
        [$header, $items] = ContractSnapshot::parts();
        $json = (new SnapshotWriter())->encode($header, $items);
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents(self::FIXTURE, $json);
        }
        self::assertSame(file_get_contents(self::FIXTURE), $json);
        $decoded = json_decode($json, true);
        self::assertSame(
            ['builder_version', 'counts', 'diagnostics', 'extractors', 'format_version', 'items', 'package', 'selection', 'source'],
            array_keys($decoded),
        );
        self::assertCount(10, $decoded['counts']);
        self::assertStringNotContainsString(sys_get_temp_dir(), $json);
        self::assertStringNotContainsString('/var/www', $json);
    }

    public function testWritesTwiceIdenticallyAndRefusesOverwrite(): void
    {
        [$header, $items] = ContractSnapshot::parts();
        $w = new SnapshotWriter();
        $a = $w->write($this->dir . '/a', $header, $items);
        shuffle($items);
        $b = $w->write($this->dir . '/b', $header, $items);
        self::assertSame(hash_file('sha256', $a['json']), hash_file('sha256', $b['json']));
        $this->expectException(SnapshotExists::class);
        $w->write($this->dir . '/a', $header, $items);
    }

    public function testInvalidOrDuplicateItemsWriteNothing(): void
    {
        [$header, $items] = ContractSnapshot::parts();
        $items[] = $items[0];
        try {
            (new SnapshotWriter())->write($this->dir . '/c', $header, $items);
            self::fail('duplicate accepted');
        } catch (InvalidItem) {
        }
        $bad = new Item(Kind::di(), 'preference:global/X', ['type' => 'Y', 'z' => 1], [new SourceLocation('a', 1)], new ExtractorRef('di', 1));
        try {
            (new SnapshotWriter())->write($this->dir . '/c', $header, [$bad]);
            self::fail('invalid accepted');
        } catch (InvalidItem) {
        }
        self::assertDirectoryDoesNotExist($this->dir . '/c');
    }

    public function testStoreLayout(): void
    {
        $l = new StoreLayout('/s/var/store');
        self::assertSame('/s/var/store/b1/hyva-themes/magento2-hyva-checkout/3.0.0.1', $l->versionDir(1, 'hyva-themes/magento2-hyva-checkout', '3.0.0.1'));
        $this->expectException(\InvalidArgumentException::class);
        $l->versionDir(1, 'hyva-themes/magento2-hyva-checkout', '../x');
    }
}
