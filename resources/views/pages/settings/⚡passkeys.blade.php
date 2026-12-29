<?php

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Lists the passkeys of the account. Adding and removing go through the Fortify routes,
 * which ask for a recent password confirmation.
 */
new class extends Component {
    #[Computed]
    public function passkeys(): Collection
    {
        return Auth::user()->passkeys()->latest()->get();
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Passkeys') }}</flux:heading>

    <x-pages::settings.layout
        :heading="__('Passkeys')"
        :subheading="__('Log in without a password, with your fingerprint, your face or the PIN of your device')"
    >
        <div class="page-stack">
            @if(session('status') === 'passkey-deleted')
                <div class="notice-success">{{ __('Passkey removed.') }}</div>
            @endif

            @if($this->passkeys->isEmpty())
                <flux:text>{{ __('No passkey yet.') }}</flux:text>
            @else
                <ul class="passkey-list">
                    @foreach($this->passkeys as $passkey)
                        <li class="passkey-item" wire:key="passkey-{{ $passkey->id }}">
                            <div>
                                <flux:heading>{{ $passkey->name }}</flux:heading>
                                <flux:text>
                                    {{ __('Added on :date', ['date' => $passkey->created_at->format('d.m.Y')]) }},
                                    {{ $passkey->last_used_at
                                        ? __('Last used on :date', ['date' => $passkey->last_used_at->format('d.m.Y')])
                                        : __('never used') }}
                                </flux:text>
                            </div>

                            <form method="POST" action="{{ route('passkey.destroy', $passkey) }}" x-data
                                x-on:submit="if (! confirm(@js(__('Remove this passkey? You will no longer be able to log in with it.')))) $event.preventDefault()">
                                @csrf
                                @method('DELETE')
                                <flux:button type="submit" variant="danger" size="sm">{{ __('Remove') }}</flux:button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div x-data="passkeyRegistration">
                <form x-show="supported" x-on:submit.prevent="register" class="page-stack">
                    <flux:input name="passkey-name" x-model="name" :label="__('Passkey name')" :placeholder="__('e.g. My phone')" required maxlength="255" />

                    <flux:button type="submit" variant="primary" icon="finger-print" x-bind:disabled="busy" data-test="passkey-register-button">
                        {{ __('Add a passkey') }}
                    </flux:button>

                    <x-passkey-error />
                </form>

                <p x-show="! supported" x-cloak class="notice-warning">{{ __('This browser does not support passkeys.') }}</p>
            </div>

            <livewire:pages::settings.two-factor.trusted-devices />
        </div>
    </x-pages::settings.layout>
</section>
