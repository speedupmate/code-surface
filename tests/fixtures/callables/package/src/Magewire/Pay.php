<?php

namespace Acme\Callables\Magewire;

class Pay extends \Magewirephp\Magewire\Component
{
    public function save(): array
    {
        return [$this->emit(...), $this->dispatchBrowserEvent(...)];
    }
}
