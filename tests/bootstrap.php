<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// The tests run without rule packs, whatever this instance's config names; the ones that need a pack load it.
putenv('CODE_SURFACE_PACKS=none');
