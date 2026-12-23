<?php

declare(strict_types=1);

namespace CodeSurface\Docs;

use CodeSurface\Diff\DiffDocument;
use CodeSurface\Diff\DiffEnricher;
use CodeSurface\Diff\DiffItem;
use CodeSurface\Diff\DocRef;
use CodeSurface\Diff\DocumentedOnly;

/**
 * Links diff items to doc entries by identifier spans and lists documented-only entries.
 */
final class DocLinker implements DiffEnricher
{
    /** Changelog sections that describe changes (unmatched entries become documented-only). */
    private const CHANGELOG_SECTIONS = ['Changed', 'Removed', 'Deprecated', 'Fixed', 'Security'];
    /** Upgrading-note sections whose entries are path lists or pointers, never documented-only. */
    private const NOTE_LINK_ONLY = ['Changelogs', 'Template Changes', 'Template changes'];

    public function __construct(private readonly DocsSources $sources)
    {
    }

    public function enrich(DiffDocument $doc): void
    {
        if (\CodeSurface\Core\CorePackages::isCore($doc->package)) {
            return; // no Hyvä notes for Magento core; and core diffs must not depend on this instance's notes clone
        }
        if (!$this->sources->available()) {
            // Recorded in the header so readers know links and coverage evidence from the notes are absent.
            $doc->docs = ['commit' => null, 'index_version' => DocsSources::INDEX_VERSION, 'diagnostics' => ['notes_missing' => 1]];
            return;
        }
        $entries = $this->sources->entries($doc->package, $doc->from['version'], $doc->to['version'], \CodeSurface\Pack\Packs::crossesMajor($doc));
        $index = new ItemIndex($doc->items);
        $diag = ['entries' => 0, 'linked' => 0, 'documented_only' => 0, 'doc_paths_unmatched' => 0];
        foreach ($entries as $e) {
            $diag['entries']++;
            $linked = false;
            $identifiers = [];
            foreach ($e->spans as $raw) {
                $span = SpanClassifier::classify($raw);
                if ($span === null) {
                    continue;
                }
                $identifiers[] = $span->value . ($span->member !== null ? '::' . $span->member : '');
                $ref = new DocRef($e->file, $e->heading, $e->anchor, $e->line, $raw);
                if ($span->form === 'package') {
                    foreach ($doc->requires as $r) {
                        if ($r->package === $span->value) {
                            $r->docs[] = $ref;
                            $linked = true;
                        }
                    }
                    continue;
                }
                $matches = $index->match($span);
                if ($matches === [] && in_array($span->form, ['short-class', 'member'], true) && !str_contains($span->value, '\\')) {
                    $matches = $this->disambiguate($index, $span, $e);
                }
                foreach ($matches as $item) {
                    $item->docs[] = $ref;
                    $linked = true;
                }
            }
            if ($linked) {
                $diag['linked']++;
                continue;
            }
            $kind = $this->sectionKind($e);
            if ($kind === 'paths') {
                if ($identifiers !== []) {
                    $diag['doc_paths_unmatched']++;
                }
                continue;
            }
            if ($kind === null || $e->type !== 'bullet') {
                continue;
            }
            $diag['documented_only']++;
            $shared = $this->sources->isShared($doc->package, $e->file);
            if ($shared) {
                $diag['documented_only_shared'] = ($diag['documented_only_shared'] ?? 0) + 1;
            }
            $doc->documentedOnly[] = new DocumentedOnly($e->file, $e->heading, $e->anchor, $e->line, $identifiers, $kind === 'change' ? null : $kind, $shared);
        }
        $doc->docs = ['commit' => (string) ($this->sources->commit() ?? 'unknown'), 'index_version' => DocsSources::INDEX_VERSION, 'diagnostics' => $diag];
    }

    /**
     * An ambiguous short class name links only when exactly one candidate has a namespace segment that the entry
     * names as a word ("the Magewire `ShippingDetailsForm` constructor"). Members keep their member filter.
     *
     * @return list<DiffItem>
     */
    private function disambiguate(ItemIndex $index, Span $span, DocEntry $e): array
    {
        $candidates = $index->candidates($span->value);
        if (count($candidates) < 2) {
            return [];
        }
        $hits = [];
        foreach ($candidates as $fqcn) {
            $segments = array_slice(explode('\\', $fqcn), 0, -1);
            foreach ($segments as $seg) {
                if (strlen($seg) > 3 && $e->mentionsWord($seg)) {
                    $hits[$fqcn] = true;
                }
            }
        }
        if (count($hits) !== 1) {
            return [];
        }
        $fqcn = (string) array_key_first($hits);
        if ($span->form === 'member') {
            return $index->match(new Span('member', $fqcn, $span->raw, $span->member));
        }
        return $index->ofClass($fqcn);
    }

    /** null = link only; 'change' = change-describing; 'paths' = file lists; 'covered'/'not-covered' = sections with a coverage verdict. */
    private function sectionKind(DocEntry $e): ?string
    {
        $path = $e->sectionPath();
        if ($path === []) {
            return null;
        }
        $verdicts = $this->sources->verdicts($e->file);
        if ($verdicts !== null) {
            return $verdicts[$path[0]] ?? null;
        }
        if (preg_match('~(^|/)upgrading-to-[^/]+\.md$~', $e->file) === 1) {
            foreach ($path as $h) {
                if (in_array($h, self::NOTE_LINK_ONLY, true)) {
                    return 'paths';
                }
            }
            return 'change';
        }
        if (preg_match('~(^|/)[\w-]*changelog[\w.-]*\.md$~', $e->file) === 1) {
            return in_array($path[1] ?? '', self::CHANGELOG_SECTIONS, true) ? 'change' : null;
        }
        return null;
    }
}
