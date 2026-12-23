<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

enum ChangeType: string
{
    case Added = 'added';
    case Removed = 'removed';
    case Changed = 'changed';
}
