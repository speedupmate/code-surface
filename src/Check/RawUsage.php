<?php

declare(strict_types=1);

namespace CodeSurface\Check;

use CodeSurface\Diff\Usage as UsageType;

/**
 * A reference found in the extension before resolution. `target` is a class name, a
 * `Class::member`, an event, handle, template id, path or name depending on `how`.
 *
 * @phpstan-type Extra array{methods?: list<string>, area?: string}
 */
final class RawUsage
{
    /** @param array<string, mixed> $extra */
    public function __construct(
        public readonly string $how,
        public readonly string $target,
        public readonly UsageType $usage,
        public readonly string $file,
        public readonly int $line,
        public readonly array $extra = [],
    ) {
    }
}
