<?php

declare(strict_types=1);

namespace CodeSurface\Pack;

/** What a pack's coverage may use of the running diff service. */
final class PackServices
{
    /** @param \Closure(string $package): \CodeSurface\Source\VersionSource $source versions of a package */
    public function __construct(
        public readonly \Closure $source,
        public readonly \CodeSurface\Store\StoreCatalog $catalog,
        public readonly ?\CodeSurface\Diff\EndpointBuilder $builder,
        public readonly \CodeSurface\Docs\DocsSources $docs,
        /** --compat: use this version of the compat layer */
        public readonly ?string $compat = null,
    ) {
    }
}
