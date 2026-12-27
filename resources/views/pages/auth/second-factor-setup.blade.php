<x-layouts::auth>
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Secure your account')" :description="__('Your role gives access to the data of the families. Add a passkey, codes by email or an authenticator app to continue.')" />

        <flux:button variant="primary" icon="finger-print" class="w-full" :href="route('passkeys.show')" data-test="setup-passkey-link">
            {{ __('Use a passkey (recommended)') }}
        </flux:button>

        <flux:button icon="envelope" class="w-full" :href="route('two-factor.show')" data-test="setup-email-code-link">
            {{ __('Receive codes by email') }}
        </flux:button>

        <flux:button icon="device-phone-mobile" class="w-full" :href="route('two-factor.show')" data-test="setup-code-link">
            {{ __('Use an authenticator app') }}
        </flux:button>

        <x-second-factor-logout />
    </div>
</x-layouts::auth>
