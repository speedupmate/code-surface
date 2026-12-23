<?php

declare(strict_types=1);

namespace CodeSurface\Diff;

/** How an extension can use an item. */
enum Usage: string
{
    case Call = 'call';
    case Override = 'override';
    case Reference = 'reference';
    case Listen = 'listen';
    case Render = 'render';
}
