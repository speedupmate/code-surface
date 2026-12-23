<?php

namespace Acme\PhpApi\Model\Concerns;

trait Talks
{
    public function say(string $word): string
    {
        return $word;
    }

    private function mumble(): void
    {
    }
}
