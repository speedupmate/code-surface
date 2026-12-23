<?php

namespace Acme\Magewire\Magewire;

use Acme\Magewire\Magewire\Base\AbstractForm;
use Magewirephp\Magewire\Attributes\Locked;
use Magewirephp\Magewire\Attributes\On;
use Magewirephp\Magewire\Features\SupportMagewireBackwardsCompatibility\HandleBackwardsCompatibility;

#[HandleBackwardsCompatibility(enabled: false)]
class Address extends AbstractForm
{
    #[Locked]
    public ?string $countryId = 'DE';
    public static string $shared = 'x';
    private string $secret = 'no';
    protected $listeners = ['address_changed' => 'refreshAddress', 'form_reset' => 'clear'];

    public function validateForm(): bool
    {
        return true;
    }

    public function updatedCountryId(string $value): void
    {
        $this->dispatchBrowserEvent('acme:country-changed');
        $this->dispatch('acme-address-' . $value);
        $this->emitUp($value);
    }

    public function refreshAddress(): void
    {
        $this->emitSelf('address_refreshed');
        $this->emit('form_saved');
    }

    public const EVENT_REJECTED = 'acme_rejected';

    public function reject(string $type): void
    {
        $this->dispatch(self::EVENT_REJECTED);
        $this->dispatch(sprintf('%s_address_saved', $type));
        $this->emit("acme_{$type}_done");
    }

    #[On('cart_updated')]
    public function onCart(): void
    {
    }

    public function __toString(): string
    {
        return '';
    }
}
