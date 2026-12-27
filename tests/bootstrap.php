<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

// The tests run without rule packs, whatever this instance's config names; the ones that need a pack load it.
putenv('CODE_SURFACE_PACKS=none');

// Folders the tests make are not writable by others, whatever the shell's umask: rule packs in such folders are refused.
umask(0022);
