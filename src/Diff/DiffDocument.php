<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\CanonicalJson;
use CodeSurface\Snapshot\Obj;

/**
 * A diff file.
 */
final class DiffDocument
{
    public const FORMAT_VERSION = 1;

    /** @var list<DiffItem> */
    public array $items = [];
    /** @var list<PackageRequireChange> */
    public array $requires = [];
    /** @var list<DocumentedOnly> */
    public array $documentedOnly = [];
    /** @var array{commit: string, index_version: int, diagnostics: array<string, int>}|null */
    public ?array $docs = null;
    /** @var array<string, array{version: string, snapshot_sha256: string}>|null provider => layer snapshot */
    public ?array $coverageLayer = null;
    /** Why no compat layer could be resolved (coverage verdicts are then `unknown`, `coverage.compat-unresolved`) */
    public ?string $coverageUnresolved = null;
    /** @var list<string> keys not reported because their side was not scanned */
    public array $unscanned = [];
    /** @var array{from: array<string, string>, to: array<string, string>} composer requires of both snapshots (not serialised) */
    public array $requiresContext = ['from' => [], 'to' => []];

    /**
     * @param array{version: string, snapshot_sha256: string} $from
     * @param array{version: string, snapshot_sha256: string} $to
     */
    public function __construct(
        public readonly string $package,
        public readonly int $builderVersion,
        public readonly int $differVersion,
        public readonly array $from,
        public readonly array $to,
    ) {
    }

    /** No compat layer to judge with: every non-additive item is `unknown`, with the reason in the header. */
    public function coverageUnknown(string $reason): void
    {
        $this->coverageLayer = [];
        $this->coverageUnresolved = \CodeSurface\Snapshot\StringCap::apply($reason);
        foreach ($this->items as $item) {
            if ($item->severity() !== Severity::Additive) {
                $item->coverage = new Coverage('unknown', 'coverage.compat-unresolved', []);
            }
        }
    }

    public function toArray(): array
    {
        $items = $this->items;
        usort($items, DiffItem::compare(...));
        $requires = $this->requires;
        usort($requires, static fn (PackageRequireChange $a, PackageRequireChange $b): int => strcmp($a->package, $b->package));
        $dOnly = $this->documentedOnly;
        usort($dOnly, static fn (DocumentedOnly $a, DocumentedOnly $b): int => strcmp($a->sortKey(), $b->sortKey()));

        $byChange = ['added' => 0, 'changed' => 0, 'removed' => 0];
        $bySeverity = ['additive' => 0, 'breaking' => 0, 'possibly-breaking' => 0];
        $verdicts = ['covered' => 0, 'not-covered' => 0, 'unknown' => 0];
        foreach ($items as $i) {
            $byChange[$i->change->value]++;
            $bySeverity[$i->severity()->value]++;
            if ($i->coverage !== null) {
                $verdicts[$i->coverage->verdict]++;
            }
        }
        $docs = null;
        if ($this->docs !== null) {
            $diag = $this->docs['diagnostics'];
            ksort($diag, SORT_STRING);
            $docs = new Obj([
                'commit' => $this->docs['commit'],
                'diagnostics' => new Obj($diag),
                'documented_only' => array_map(static fn (DocumentedOnly $d): Obj => $d->toObj(), $dOnly),
                'index_version' => $this->docs['index_version'],
            ]);
        }
        $coverage = null;
        if ($this->coverageLayer !== null) {
            $layer = [];
            foreach ($this->coverageLayer as $provider => $snap) {
                $layer[$provider] = new Obj($snap);
            }
            $coverage = new Obj(['layer' => new Obj($layer), 'verdicts' => new Obj($verdicts)] + ($this->coverageUnresolved === null ? [] : ['unresolved' => $this->coverageUnresolved]));
        }
        $unscanned = array_values(array_unique($this->unscanned));
        sort($unscanned, SORT_STRING);
        return [
            'builder_version' => $this->builderVersion,
            'counts' => new Obj($byChange + ['by_severity' => new Obj($bySeverity)]),
            'coverage' => $coverage,
            'diff_format_version' => self::FORMAT_VERSION,
            'differ_version' => $this->differVersion,
            'docs' => $docs,
            'from' => new Obj($this->from),
            'items' => array_map(static fn (DiffItem $i): array => $i->toArray(), $items),
            'package' => new Obj(['name' => $this->package, 'requires' => array_map(static fn (PackageRequireChange $r): Obj => $r->toObj(), $requires)]),
            'to' => new Obj($this->to),
            'unscanned' => $unscanned,
        ];
    }

    public function encode(): string
    {
        return CanonicalJson::encode(new Obj($this->toArray()));
    }

    /** The diff.json written to stores (b10): compact canonical JSON. */
    public function encodeCompact(): string
    {
        return CanonicalJson::encodeCompact(new Obj($this->toArray())) . "\n";
    }
}
