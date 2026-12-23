<?php

namespace Acme\PhpApi\Model;

final readonly class Value
{
    public function __construct(public string $value)
    {
        $x = new class () {
            public function hidden(): void
            {
            }
        };
    }
}
