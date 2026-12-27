<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Core\Distributions;

/**
 * Branch names of the surfaces repos: `surface/<set>-<version>`, e.g. `surface/magento-2.4.9`, `surface/mage-os-4.2.0`,
 * `surface/hyva-theme-module-1.5.7`. The store generation is not in the name but in the branch's manifest
 * (`builder_version`): SurfacesRepo leaves out branches of another generation. The index of a codebase is `surface/<codebase>`.
 */
final class SurfacesBranch
{
    public const PREFIX = 'surface/';
    /** Start of the commit message of a codebase's index (Codebase\CodebaseRepo), which shares the prefix with the releases */
    public const CODEBASE = 'codebase ';

    /** @return array<string, string> branch => commit, of the releases or of the codebases of a repo */
    public static function all(\CodeSurface\Source\GitReader $git, bool $codebases = false): array
    {
        $out = [];
        foreach (array_filter(explode("\n", (string) $git->tryRun('for-each-ref', '--format=%(objectname) %(refname:short) %(contents:subject)', 'refs/heads/' . self::PREFIX))) as $line) {
            [$commit, $branch, $subject] = explode(' ', $line, 3) + [2 => ''];
            if (str_starts_with($subject, self::CODEBASE) === $codebases) {
                $out[$branch] = $commit;
            }
        }
        return $out;
    }

    /** @param string $release `<set>-<version>`; a distribution's branch prefix may differ from its id: `mageos-4.2.0` gives `surface/mage-os-4.2.0` */
    public static function name(string $release): string
    {
        $d = Distributions::of($release);
        return self::PREFIX . ($d === null ? $release : $d->branchPrefix() . '-' . Distributions::version($release));
    }
}
