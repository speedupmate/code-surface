<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

use CodeSurface\Snapshot\Obj;

final class Coverage
{
    public const VERDICTS = ['covered', 'not-covered', 'unknown'];

    /** @param list<Evidence> $evidence in precedence order */
    public function __construct(
        public readonly string $verdict,
        public readonly string $reason,
        public readonly array $evidence,
        public readonly ?string $provider = null,
    ) {
    }

    public function toObj(): Obj
    {
        return new Obj([
            'evidence' => array_map(static fn (Evidence $e): Obj => $e->toObj(), $this->evidence),
            'provider' => $this->provider,
            'reason' => $this->reason,
            'verdict' => $this->verdict,
        ]);
    }
}
