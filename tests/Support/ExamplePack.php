<?php

declare(strict_types=1);

namespace CodeSurface\Tests\Support;

use CodeSurface\Pack\Packs;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Loads the invented rule pack (tests/fixtures/pack) for each test, in this process and the ones it starts. */
trait ExamplePack
{
    #[Before]
    protected function loadExamplePack(): void
    {
        $dir = dirname(__DIR__) . '/fixtures/pack';
        putenv("CODE_SURFACE_PACKS=$dir");
        Packs::load([$dir]);
    }

    #[After]
    protected function unloadExamplePack(): void
    {
        putenv('CODE_SURFACE_PACKS=none');
        Packs::load([]);
    }
}
