<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Pack\Packs;

/** Without a rule pack that knows a compat layer: what the layer covers of a diff to a new major version is unknown. */
final class CoverageUnknown implements DiffEnricher
{
    public const REASON = 'no rule pack that knows the compat layer is installed (setting packs)';

    /** Whether a stored diff's reason still holds: there is still no such pack. */
    public static function stillHolds(string $reason): bool
    {
        return $reason === self::REASON && Packs::coverage() === null;
    }

    public function enrich(DiffDocument $doc): void
    {
        if (Packs::crossesMajor($doc)) {
            $doc->coverageUnknown(self::REASON);
        }
    }
}
