<x-layouts::auth>
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Code received by email')" :description="__('Enter the 6-digit code sent to :email.', ['email' => $email])" />

        <form method="POST" action="{{ route('email-code.store') }}" class="page-stack">
            @csrf
            <flux:input name="code" :label="__('Code')" inputmode="numeric" autocomplete="one-time-code" required autofocus maxlength="20" />

            <flux:text>{{ __('This device will be remembered: the code will not be asked here again for :days days after each login.', ['days' => App\Models\TrustedDevice::VALIDITY_DAYS]) }}</flux:text>

            <flux:button type="submit" variant="primary" class="w-full" data-test="email-code-button">{{ __('Continue') }}</flux:button>
        </form>

        <form method="POST" action="{{ route('email-code.send') }}">
            @csrf
            <flux:button type="submit" variant="ghost" class="w-full" data-test="email-code-resend-button">{{ __('Send a new code') }}</flux:button>
        </form>

        @if($hasApp)
            <flux:button variant="ghost" class="w-full" :href="route('two-factor.login')">{{ __('Use a code from my authenticator app') }}</flux:button>
        @endif
    </div>
</x-layouts::auth>
