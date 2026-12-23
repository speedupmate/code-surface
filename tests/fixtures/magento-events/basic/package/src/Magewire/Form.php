<?php

namespace Acme\Events\Magewire;

class Form extends \Magewirephp\Magewire\Component
{
    public function save(): void
    {
        $this->dispatch('browser_only');
    }
}
