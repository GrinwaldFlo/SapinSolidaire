<x-layouts::auth>
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Confirm that it is you')" :description="__('Your password is not enough to access this page.')" />

        @if($hasPasskey)
            <div x-data="passkeyLogin(@js(['options' => route('passkey.confirm-options', absolute: false), 'submit' => route('passkey.confirm', absolute: false)]))" class="passkey-block">
                <flux:button type="button" variant="primary" icon="finger-print" class="w-full" x-on:click="login" x-bind:disabled="busy || ! supported" data-test="challenge-passkey-button">
                    {{ __('Use my passkey') }}
                </flux:button>

                <p x-show="! supported" x-cloak class="notice-warning">{{ __('This browser does not support passkeys.') }}</p>
                <x-passkey-error />
            </div>
        @endif

        @if($hasCode)
            <form method="POST" action="{{ route('second-factor.code') }}">
                @csrf
                <flux:button type="submit" icon="device-phone-mobile" class="w-full" data-test="challenge-code-button">
                    {{ __('Use a code from my authenticator app') }}
                </flux:button>
            </form>
        @endif

        @if($hasEmailCode)
            <form method="POST" action="{{ route('second-factor.code') }}">
                @csrf
                <input type="hidden" name="method" value="email">
                <flux:button type="submit" icon="envelope" class="w-full" data-test="challenge-email-code-button">
                    {{ __('Receive a code by email') }}
                </flux:button>
            </form>
        @endif

        <x-second-factor-logout />
    </div>
</x-layouts::auth>
