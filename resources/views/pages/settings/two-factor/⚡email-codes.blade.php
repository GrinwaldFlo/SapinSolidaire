<?php

use App\Services\EmailCodes;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;

/**
 * 2FA codes received by email: enabled once a first code is entered.
 */
new class extends Component {
    #[Locked]
    public bool $enabled = false;

    #[Locked]
    public bool $codeSent = false;

    #[Validate('required|string|max:20', onUpdate: false)]
    public string $code = '';

    public function mount(): void
    {
        $this->enabled = Auth::user()->hasEmailCodesEnabled();
    }

    public function sendCode(EmailCodes $emailCodes): void
    {
        $this->reset('code');
        $this->resetErrorBag();
        $this->codeSent = true;

        if (! $emailCodes->send(Auth::user())) {
            $this->addError('code', EmailCodes::tooManySendsMessage());
        }
    }

    public function confirm(EmailCodes $emailCodes, SecondFactor $secondFactor, TrustedDevices $trustedDevices): void
    {
        $this->validate();
        $user = Auth::user();

        if (! $emailCodes->verify($user, $this->code)) {
            $this->addError('code', __('This code is wrong or has expired. Try again or ask for a new code.'));

            return;
        }

        $user->forceFill(['email_code_confirmed_at' => now()])->save();
        $secondFactor->markVerified($user);
        $trustedDevices->trustIfRemembered($user);

        $this->reset('code', 'codeSent');
        $this->enabled = true;
        $this->dispatch('trusted-devices-changed');
    }

    public function disable(TrustedDevices $trustedDevices): void
    {
        $user = Auth::user();
        $user->forceFill(['email_code_confirmed_at' => null])->save();
        $trustedDevices->forgetUnlessSecondFactorRemains($user);

        $this->enabled = false;
        $this->dispatch('trusted-devices-changed');
    }
}; ?>

<div class="page-stack">
    <div class="action-bar">
        <flux:heading size="lg" level="3">{{ __('Codes by email') }}</flux:heading>
        <flux:badge :color="$enabled ? 'green' : 'red'">{{ $enabled ? __('Enabled') : __('Disabled') }}</flux:badge>
    </div>

    <flux:text>{{ __('When you log in on a new device, a code is sent to :email.', ['email' => auth()->user()->email]) }}</flux:text>

    @if($enabled)
        <flux:button variant="danger" wire:click="disable" data-test="email-codes-disable-button">{{ __('Stop using codes by email') }}</flux:button>
    @elseif($codeSent)
        <form wire:submit="confirm" class="page-stack">
            <flux:input wire:model="code" :label="__('Enter the code you received by email')" inputmode="numeric" autocomplete="one-time-code" required maxlength="20" data-test="email-code-input" />

            <div class="action-bar">
                <flux:button type="submit" variant="primary" data-test="email-codes-confirm-button">{{ __('Confirm the code') }}</flux:button>
                <flux:button type="button" variant="ghost" wire:click="sendCode">{{ __('Send a new code') }}</flux:button>
            </div>
        </form>
    @else
        <flux:button variant="primary" icon="envelope" wire:click="sendCode" data-test="email-codes-enable-button">{{ __('Use codes by email') }}</flux:button>
    @endif
</div>
