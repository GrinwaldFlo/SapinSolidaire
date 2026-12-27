<?php

namespace App\Http\Middleware;

use App\Services\UserSessions;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Closes the sessions opened before UserSessions::revokeAll() (lost device). In the web group, Livewire
 * updates included.
 */
class EnsureSessionNotRevoked
{
    public function __construct(private UserSessions $sessions) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $this->sessions->isRevoked($user)) {
            return $next($request);
        }

        Auth::guard('web')->logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        // Never go on as a guest: the "auth" middleware may already have accepted the request
        throw new AuthenticationException(redirectTo: route('login'));
    }
}
