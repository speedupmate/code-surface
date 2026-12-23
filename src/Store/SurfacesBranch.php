<?php

declare(strict_types=1);

namespace CodeSurface\Store;

use CodeSurface\Core\Distributions;

/**
 * Branch names of the surfaces repos: `surface/<set>-<version>`, e.g. `surface/magento-2.4.9`, `surface/mage-os-4.2.0`,
 * `surface/hyva-theme-module-1.5.7`. The store generation is not in the name but in the branch's manifest
 * (`builder_version`): SurfacesRepo leaves out branches of another generation.
 */
final class SurfacesBranch
{
    public const PREFIX = 'surface/';

    /** @param string $release `<set>-<version>`; a distribution's branch prefix may differ from its id: `mageos-4.2.0` gives `surface/mage-os-4.2.0` */
    public static function name(string $release): string
    {
        $d = Distributions::of($release);
        return self::PREFIX . ($d === null ? $release : $d->branchPrefix() . '-' . Distributions::version($release));
    }
}
