<?php

namespace Acme\Ext\Magewire;

class Pay extends \Magewirephp\Magewire\Component
{
    protected $listeners = ['acme_saved' => 'refresh'];

    public function save(): void
    {
        $this->emit('acme_paid');
        $this->dispatchBrowserEvent('acme:paid');
    }
}
