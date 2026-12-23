<?php

declare(strict_types=1);

namespace CodeSurface\Diff\Rules;

use CodeSurface\Diff\ChangeType;
use CodeSurface\Diff\PackageRequireChange;
use CodeSurface\Diff\Severity;
use CodeSurface\Pack\Pack;
use CodeSurface\Pack\Packs;
use CodeSurface\Version\Constraints;

/** Rules for a package's own requirements (composer.json). */
final class PackageRules
{
    private const CORE = ['php', 'magento/'];

    /** @return list<string> */
    public function ruleIds(): array
    {
        return ['package.require.added', 'package.require.changed', 'package.require.major-changed', 'package.require.removed'];
    }

    public function classify(string $package, ?string $before, ?string $after): PackageRequireChange
    {
        $core = false;
        foreach ([...self::CORE, ...Packs::merge(static fn (Pack $p): array => $p->vendors())] as $c) {
            $core = $core || $package === $c || (str_ends_with($c, '/') && str_starts_with($package, $c));
        }
        if ($before === null || $after === null) {
            return new PackageRequireChange($package, $before, $after, $before === null ? ChangeType::Added : ChangeType::Removed,
                $core ? Severity::Breaking : Severity::PossiblyBreaking, $before === null ? 'package.require.added' : 'package.require.removed');
        }
        $mb = Constraints::lowestMajor($before);
        $ma = Constraints::lowestMajor($after);
        $major = $mb !== null && $ma !== null && $mb !== $ma;
        return new PackageRequireChange($package, $before, $after, ChangeType::Changed,
            $major ? Severity::Breaking : Severity::PossiblyBreaking, $major ? 'package.require.major-changed' : 'package.require.changed');
    }
}
