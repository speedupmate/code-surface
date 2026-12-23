<?php

declare(strict_types=1);

namespace CodeSurface\Store;

/** Another process held a store lock longer than store_lock_timeout. */
final class StoreBusy extends \RuntimeException
{
}
