<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Snapshot\Obj;

/** An item the extension uses that is deprecated in the to-version (`deprecated_uses` in check.json): it still works. */
final class DeprecatedUse
{
    /** @var array<string, Usage> usage id => usage */
    public array $usages = [];

    /** @param string $note what the @deprecated tag says, can be empty @param bool $new not deprecated in the from-version yet */
    public function __construct(
        public readonly string $kind,
        public readonly string $key,
        public readonly string $note,
        public readonly bool $new,
    ) {
    }

    public function toObj(): Obj
    {
        $places = [];
        foreach ($this->usages as $u) {
            // one line can use an item in more than one way
            $places["{$u->file}|{$u->line}"] ??= ['file' => $u->file, 'how' => $u->how, 'line' => $u->line];
        }
        $places = array_values($places);
        usort($places, static fn (array $a, array $b): int => strcmp($a['file'], $b['file']) ?: $a['line'] <=> $b['line']);
        return new Obj(['key' => $this->key, 'kind' => $this->kind, 'new' => $this->new, 'note' => $this->note, 'places' => array_map(static fn (array $p): Obj => new Obj($p), $places)]);
    }
}
