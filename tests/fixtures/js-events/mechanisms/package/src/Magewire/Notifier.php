<?php

namespace Acme\Js\Magewire;

class Notifier extends \Magewirephp\Magewire\Component
{
    public function notify(): void
    {
        $this->dispatch('acme:saved-from-server');
        $this->dispatchBrowserEvent('acme:legacy-browser');
    }
}
