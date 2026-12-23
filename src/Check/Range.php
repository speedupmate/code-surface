<?php

declare(strict_types=1);

namespace CodeSurface\Check;

final class Range
{
    /** @param ?string $direction Magento core default range: forward, backward or override; null elsewhere */
    public function __construct(public readonly string $package, public readonly string $from, public readonly string $to, public readonly string $reason, public readonly ?string $direction = null)
    {
    }
}
