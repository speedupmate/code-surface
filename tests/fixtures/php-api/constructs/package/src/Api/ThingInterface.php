<?php

declare(strict_types=1);

namespace Acme\PhpApi\Api;

/**
 * @api
 */
interface ThingInterface extends \Countable, \Stringable
{
    public const KIND = 'thing';

    public function run(int $times = 1): static;
}
