<?php

namespace App\Http\Controllers;

use App\Services\EmailCodes;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

/**
 * Pages where RequireSecondFactor sends the admins and organizers.
 */
class SecondFactorController extends Controller
{
    public function setup(Request $request): View|RedirectResponse
    {
        return $request->user()->hasSecondFactor()
            ? redirect()->route('dashboard')
            : view('pages::auth.second-factor-setup');
    }

    public function challenge(Request $request, SecondFactor $secondFactor): View|RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasSecondFactor() || $secondFactor->isVerified($user)) {
            return redirect()->route('dashboard');
        }

        return view('pages::auth.second-factor-challenge', [
            'hasPasskey' => $user->hasPasskeysEnabled(),
            'hasCode' => $user->hasEnabledTwoFactorAuthentication(),
            'hasEmailCode' => $user->hasEmailCodesEnabled(),
        ]);
    }

    /**
     * Ask for the 2FA code with the login pages (authenticator app: page of Fortify, or code by email):
     * the session goes back to "password accepted, code expected".
     */
    public function code(Request $request, EmailCodes $emailCodes, TrustedDevices $trustedDevices): RedirectResponse
    {
        $user = $request->user();
        $byEmail = $request->input('method') === 'email';
        abort_unless($byEmail ? $user->hasEmailCodesEnabled() : $user->hasEnabledTwoFactorAuthentication(), 404);

        $guard = Auth::guard('web');
        $remember = $trustedDevices->isRemembered($user);
        $guard->logoutCurrentDevice();
        $request->session()->regenerate();
        $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => $remember]);

        return $byEmail ? $emailCodes->sendForLogin($user) : redirect()->route('two-factor.login');
    }
}
