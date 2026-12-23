<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;

final class Evidence
{
    public const TYPES = ['doc-not-covered', 'doc-covered', 'alias', 'same-key', 'event-bridge', 'pattern', 'plugin-on-class'];
    public const DECIDING_COVERED = ['doc-covered', 'alias', 'same-key', 'event-bridge'];

    /** @return list<string> the upgrade notes, and the parts of a compat layer a rule pack knows */
    public static function providers(): array
    {
        $providers = ['docs', ...\CodeSurface\Pack\Packs::merge(static fn (\CodeSurface\Pack\Pack $p): array => $p->coverageProviders())];
        foreach (\CodeSurface\Pack\Packs::missing() as $pack) {
            array_push($providers, ...$pack['coverage_providers']);
        }
        return $providers;
    }

    public function __construct(
        public readonly string $type,
        public readonly string $provider,
        public readonly string $ref,
        public readonly ?string $detail = null,
    ) {
    }

    public function toObj(): Obj
    {
        return new Obj(['detail' => $this->detail, 'provider' => $this->provider, 'ref' => $this->ref, 'type' => $this->type]);
    }
}
