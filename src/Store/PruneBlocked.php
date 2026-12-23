<?php

declare(strict_types=1);

namespace CodeSurface\Store;

/** A prune stopped before deleting anything: paths the current user cannot delete. */
final class PruneBlocked extends \RuntimeException
{
    /** @param list<array{path: string, owner: string, group: string, mode: string, writable_by: string}> $blockers */
    public function __construct(public readonly array $blockers)
    {
        parent::__construct(count($blockers) . ' path(s) cannot be deleted by this user; nothing was deleted');
    }
}
