<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Snapshot\Obj;

/** A usage that hits a diff item. */
final class Finding
{
    public const SEVERITY_RANK = ['breaking' => 0, 'possibly-breaking' => 1, 'additive' => 2];

    /**
     * @param array<string, mixed> $item diff item as decoded from diff.json
     */
    public function __construct(
        public readonly Usage $usage,
        public readonly array $item,
        public readonly string $via,
        /** caller-aware severity when lower than the diff's impact for this usage */
        public readonly ?string $rated = null,
        public readonly ?string $ratedReason = null,
    ) {
    }

    public function severity(): string
    {
        return $this->rated ?? $this->item['impacts'][$this->usage->usage->value] ?? $this->item['severity'];
    }

    public function toObj(): Obj
    {
        $cov = $this->item['coverage'];
        return new Obj([
            'change' => $this->item['change'],
            'coverage' => $cov === null ? null : new Obj(['provider' => $cov['provider'], 'reason' => $cov['reason'], 'verdict' => $cov['verdict']]),
            'docs' => array_map(static fn (array $r): Obj => new Obj(['anchor' => $r['anchor'], 'file' => $r['file'], 'line' => $r['line']]), $this->item['docs']),
            'item' => new Obj(['key' => $this->item['key'], 'kind' => $this->item['kind']]),
            'rules' => $this->item['rules'],
            'severity' => $this->severity(),
            'severity_reason' => $this->ratedReason,
            'usage' => $this->usage->toObj(),
            'via' => $this->via,
        ]);
    }

    public static function compare(self $a, self $b): int
    {
        return (self::SEVERITY_RANK[$a->severity()] <=> self::SEVERITY_RANK[$b->severity()])
            ?: strcmp($a->usage->file, $b->usage->file) ?: ($a->usage->line <=> $b->usage->line)
            ?: strcmp($a->item['key'], $b->item['key']) ?: strcmp($a->usage->how, $b->usage->how);
    }
}
