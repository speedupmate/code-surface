<?php

declare(strict_types=1);

namespace CodeSurface\Pack\MageOs;

use CodeSurface\Pack\Pack;

/** Mage-OS, a distribution of Magento Open Source. What differs from Magento belongs in this folder. */
final class MageOsPack extends Pack
{
    public function id(): string
    {
        return 'mage-os';
    }

    public function label(): string
    {
        return 'Mage-OS';
    }

    public function distributions(): array
    {
        return [new MageOs()];
    }
}
