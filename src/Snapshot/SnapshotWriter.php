<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * Writes surface.json (and surface.md when a renderer is given) atomically into a folder that does not
 * already hold a snapshot. A store generation is never modified.
 */
final class SnapshotWriter
{
    public function __construct(
        private readonly ItemValidator $validator = new ItemValidator(),
        private readonly ?MarkdownRenderer $renderer = null,
    ) {
    }

    /**
     * @param array<string, mixed> $header from SnapshotHeader::build()
     * @param list<Item> $items
     * @return array{json: string, md: ?string} written paths
     */
    public function write(string $dir, array $header, array $items): array
    {
        $json = $this->encode($header, $items);
        $md = $this->renderer?->render(json_decode($json, false, 512, JSON_THROW_ON_ERROR));

        if (file_exists($dir . '/surface.json') || file_exists($dir . '/surface.md')) {
            throw new SnapshotExists("A snapshot already exists in $dir; store generations are never modified (bump the builder version to rebuild).");
        }
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create $dir");
        }
        $written = ['json' => $dir . '/surface.json', 'md' => null];
        self::atomic($written['json'], $json);
        if ($md !== null) {
            $written['md'] = $dir . '/surface.md';
            self::atomic($written['md'], $md);
        }
        return $written;
    }

    /**
     * @param array<string, mixed> $header
     * @param list<Item> $items
     */
    public function encode(array $header, array $items): string
    {
        $this->validator->assertUnique($items);
        foreach ($items as $item) {
            $this->validator->validate($item);
        }
        usort($items, Item::compare(...));
        $doc = $header;
        $doc['items'] = array_map(static fn (Item $i): array => $i->toArray(), $items);
        // compact (b10): store files are the same bytes as in the surfaces repo, so snapshot and diff
        // sha256s, and the reports built on them, do not depend on where a file came from
        return CanonicalJson::encodeCompact(new Obj($doc)) . "\n";
    }

    private static function atomic(string $path, string $content): void
    {
        $tmp = dirname($path) . '/.' . basename($path) . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content) !== strlen($content) || !rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot write $path");
        }
    }
}
