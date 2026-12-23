<?php

declare(strict_types=1);

namespace CodeSurface\Snapshot;

/**
 * One snapshot item. Identity is (kind, key).
 */
final class Item
{
    public const MAX_SOURCES = 50;

    /** @var list<SourceLocation> */
    public readonly array $sources;
    public readonly ?int $sourceTruncated;

    /**
     * @param array<string, mixed> $attributes
     * @param list<SourceLocation> $sources
     */
    public function __construct(
        public readonly Kind $kind,
        public readonly string $key,
        public readonly array $attributes,
        array $sources,
        public readonly ExtractorRef $extractor,
    ) {
        $unique = [];
        foreach ($sources as $s) {
            $unique[$s->path . "\0" . $s->line . "\0" . ($s->endLine ?? '')] = $s;
        }
        $sources = array_values($unique);
        usort($sources, SourceLocation::compare(...));
        $total = count($sources);
        $this->sourceTruncated = $total > self::MAX_SOURCES ? $total : null;
        $this->sources = array_slice($sources, 0, self::MAX_SOURCES);
    }

    public function id(): string
    {
        return $this->kind->value . "\0" . $this->key;
    }

    /** @return array<string, mixed> raw envelope; CanonicalJson normalises it */
    public function toArray(): array
    {
        $out = [
            'attributes' => new Obj($this->attributes),
            'extractor' => new Obj(['id' => $this->extractor->id, 'version' => $this->extractor->version]),
            'key' => $this->key,
            'kind' => $this->kind->value,
            'source' => array_map(static fn (SourceLocation $s): Obj => new Obj($s->toArray()), $this->sources),
        ];
        if ($this->sourceTruncated !== null) {
            $out['source_truncated'] = $this->sourceTruncated;
        }
        return $out;
    }

    /** Rebuild an item from its decoded JSON envelope (objects decoded as stdClass). */
    public static function fromJson(\stdClass $json): self
    {
        $sources = array_map(
            static fn (\stdClass $s): SourceLocation => new SourceLocation($s->path, $s->line, $s->end_line ?? null),
            $json->source,
        );
        $attrs = self::toObj($json->attributes);
        return new self(
            Kind::from($json->kind),
            $json->key,
            $attrs->values,
            $sources,
            new ExtractorRef($json->extractor->id, $json->extractor->version),
        );
    }

    private static function toObj(mixed $v): mixed
    {
        if ($v instanceof \stdClass) {
            return new Obj(array_map(self::toObj(...), get_object_vars($v)));
        }
        if (is_array($v)) {
            return array_map(self::toObj(...), $v);
        }
        return $v;
    }

    /** Sort by kind, then key, byte order. */
    public static function compare(self $a, self $b): int
    {
        return strcmp($a->kind->value, $b->kind->value) ?: strcmp($a->key, $b->key);
    }
}
