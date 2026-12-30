<?php

namespace App\Http\Middleware;

use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admins and organizers (Role::SECOND_FACTOR_ROLES) use the site only once their session proved a passkey or
 * a 2FA code, or comes from a trusted device. In the web group: every page is closed to them unless listed here, new ones included.
 */
class RequireSecondFactor
{
    /**
     * Always open. The Livewire update route is checked again with the route of the page (persistent middleware).
     * Upload and preview (proof of the family form) only accept signed URLs, given by a page already open.
     */
    private const PUBLIC_ROUTES = ['home', 'gift.form', 'logout', '*livewire.update', 'livewire.upload-file', 'livewire.preview-file'];

    /**
     * Account having a passkey or 2FA, not proved in this session (password only, "remember me").
     * Never the settings: a stolen password could be used to add another passkey.
     */
    private const CHALLENGE_ROUTES = ['second-factor.challenge', 'second-factor.code', 'passkey.confirm-options', 'passkey.confirm'];

    /**
     * Account having neither: only what is needed to add one.
     */
    private const SETUP_ROUTES = [
        'second-factor.setup',
        'password.confirm', 'password.confirm.store', 'password.confirmation',
        'passkeys.show', 'passkey.registration-options', 'passkey.store',
        'two-factor.show',
    ];

    public function __construct(private SecondFactor $secondFactor, private TrustedDevices $trustedDevices) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $request->routeIs(self::PUBLIC_ROUTES) || ! $user->requiresSecondFactor()) {
            return $next($request);
        }

        $hasSecondFactor = $user->hasSecondFactor();

        if ($hasSecondFactor && $this->secondFactor->isVerified($user)) {
            return $next($request);
        }

        // Session reopened by "remember me" in a browser that already proved a second factor
        if ($hasSecondFactor && $this->trustedDevices->recognize($user)) {
            $this->secondFactor->markVerified($user);

            return $next($request);
        }

        if ($request->routeIs($hasSecondFactor ? self::CHALLENGE_ROUTES : self::SETUP_ROUTES)) {
            return $next($request);
        }

        abort_if($request->expectsJson(), 403, 'Double authentification requise.');

        return redirect()->guest(route($hasSecondFactor ? 'second-factor.challenge' : 'second-factor.setup'));
    }
}
