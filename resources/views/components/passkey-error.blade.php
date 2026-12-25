{{-- Error of the passkey Alpine components (resources/js/passkeys.js): one message per error code --}}
@foreach([
    'cancelled' => __('Cancelled or timed out. Please try again.'),
    'exists' => __('This device already has a passkey for your account.'),
    'throttled' => __('Too many attempts. Please wait a minute.'),
    'expired' => __('The page has expired. Please reload it and try again.'),
    'domain' => __('Passkeys do not work at this address. Please contact an administrator.'),
    'refused' => __('The passkey was not accepted. Try again or use your password.'),
] as $code => $message)
    <p x-show="error === '{{ $code }}'" x-cloak class="field-error" role="alert">{{ $message }}</p>
@endforeach
