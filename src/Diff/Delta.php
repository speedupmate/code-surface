<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/**
 * One raw difference between two attribute sets, before classification.
 * Types: scalar, set (before = removed members, after = added members), param-added, param-removed,
 * param-renamed, param-changed (path params[i].<attr>), inherited (declaration moved), object (path a.b.c).
 */
final class Delta
{
    public function __construct(
        public readonly string $type,
        public readonly string $path,
        public readonly mixed $before,
        public readonly mixed $after,
    ) {
    }

    /** Top-level attribute name of the path. */
    public function attribute(): string
    {
        return (string) preg_replace('~[.\[].*$~', '', $this->path);
    }
}
