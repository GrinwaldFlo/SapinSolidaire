/**
 * Passkey buttons (Alpine components) of the login page and of the settings.
 * The client library is only loaded when a button is used: families never download it.
 */

const HTTP_ERRORS = { 419: 'expired', 423: 'expired', 429: 'throttled' };

// Error codes shown by the x-passkey-error Blade component
function errorCode(error, library) {
    if (error instanceof library.UserCancelledError) return 'cancelled';
    if (error instanceof library.PasskeyExistsError) return 'exists';
    if (error instanceof library.InvalidDomainError) return 'domain';
    if (error instanceof library.ServerError) return HTTP_ERRORS[error.status] ?? 'refused';

    return 'refused';
}

function passkeyComponent(extra) {
    return {
        supported: typeof window.PublicKeyCredential === 'function',
        busy: false,
        error: null,

        async run(ceremony) {
            if (this.busy) return;

            this.busy = true;
            this.error = null;

            let library = null;

            try {
                library = await import('@laravel/passkeys');
                await ceremony(library.Passkeys);
            } catch (error) {
                // Library not loaded: file of a former version, removed by an update of the site
                this.error = library ? errorCode(error, library) : 'expired';
                this.busy = false;
            }
        },

        ...extra,
    };
}

document.addEventListener('alpine:init', () => {
    // routes: other endpoints than the login ones, to confirm the identity of the logged in user
    window.Alpine.data('passkeyLogin', (routes = undefined) => passkeyComponent({
        login() {
            return this.run(async (passkeys) => {
                const remember = document.querySelector('[name="remember"]')?.checked ?? false;
                const response = await passkeys.verify({ remember, routes });

                window.location.assign(response.redirect);
            });
        },
    }));

    window.Alpine.data('passkeyRegistration', () => passkeyComponent({
        name: '',

        register() {
            return this.run(async (passkeys) => {
                await passkeys.register({ name: this.name.trim() });

                window.location.reload();
            });
        },
    }));
});
