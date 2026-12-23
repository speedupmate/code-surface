<?php

declare(strict_types=1);

use CodeSurface\Pack\Pack;

/** An invented rule pack, as one outside the tool: a private package that decides the theme line and has a data file. */
return new class extends Pack {
    public function id(): string
    {
        return 'acme-checkout';
    }

    public function label(): string
    {
        return 'Acme Checkout';
    }

    public function packages(): array
    {
        return ['acme/checkout' => ['sharing' => 'private', 'sources_branch' => 'acme-checkout']];
    }

    public function checkable(): array
    {
        return ['acme/checkout'];
    }

    public function lineDeciders(): array
    {
        return ['acme/checkout' => 'Acme Checkout'];
    }

    public function diffPairs(): array
    {
        return ['acme/checkout' => [['1.3.16', '3.0.0']]];
    }

    public function dataFiles(): array
    {
        return ['acme/checkout' => ['README.md']];
    }
};
