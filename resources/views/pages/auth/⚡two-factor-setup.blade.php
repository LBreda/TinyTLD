<?php

use Laravel\Fortify\Features;
use Livewire\Attributes\On;
use Livewire\Component;

new class extends Component {
    #[On('two-factor-enabled')]
    public function complete(): void
    {
        if (auth()->user()->fresh()->hasEnabledTwoFactorAuthentication()) {
            $this->redirectRoute('dashboard', navigate: true);
        }
    }
}; ?>

<section class="w-full max-w-xl mx-auto space-y-6">
    <flux:heading size="xl">{{ __('two_factor.title') }}</flux:heading>
    <flux:text>{{ __('two_factor.required_description') }}</flux:text>

    <flux:button variant="primary" wire:click="$dispatch('start-two-factor-setup')">
        {{ __('two_factor.enable') }}
    </flux:button>

    <livewire:pages::settings.two-factor-setup-modal :requires-confirmation="Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm')" />

    @if (Features::canManagePasskeys())
        <flux:text>{{ __('two_factor.passkey_setup_description') }}</flux:text>
        <x-passkey-registration onboarding />
    @endif
</section>