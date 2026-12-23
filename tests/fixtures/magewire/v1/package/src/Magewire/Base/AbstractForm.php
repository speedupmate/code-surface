<?php

namespace Acme\Magewire\Magewire\Base;

use Magewirephp\Magewire\Component;

abstract class AbstractForm extends Component
{
    public array $data = [];
    protected $uncallables = ['internalSave'];
    protected $loader = ['save' => 'Saving…', 'data'];
    protected $listeners = ['form_reset' => 'reset', 'refresh'];

    public function mount(): void
    {
    }

    public function save(): bool
    {
        $this->emit('form_saved');
        $this->emitTo('acme.summary', 'form_saved_to');
        return true;
    }

    public function internalSave(): void
    {
    }

    public function reset(string $reason = ''): void
    {
    }

    abstract public function validateForm(): bool;

    protected function helper(): void
    {
    }

    public static function create(): void
    {
    }
}
