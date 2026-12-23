<?php

declare(strict_types=1);

namespace CodeSurface\Package;

/** Every package the tool's configuration names (docs, diff pairs, packages, checkable packages), sorted. */
final class KnownPackages
{
    /** @return list<string> */
    public static function all(): array
    {
        $names = array_merge(
            \CodeSurface\Docs\DocsSources::documented(),
            \CodeSurface\Diff\ChainPlanner::load()->packages(),
            PackageConfig::load()->names(),
            \CodeSurface\Check\RangeResolver::checkable(),
        );
        $names = array_values(array_unique($names));
        sort($names, SORT_STRING);
        return $names;
    }
}
