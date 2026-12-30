<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EmailCodes;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use App\Services\UserLoginLog;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse;

/**
 * Login with a code received by email, once the password is accepted (same session keys as Fortify).
 */
class EmailCodeLoginController extends Controller
{
    public function __construct(private EmailCodes $emailCodes) {}

    public function show(Request $request): View
    {
        $user = $this->challengedUser($request);

        return view('pages::auth.email-code-challenge', [
            'email' => $user->email,
            'hasApp' => $user->hasEnabledTwoFactorAuthentication(),
        ]);
    }

    public function send(Request $request): RedirectResponse
    {
        return $this->emailCodes->sendForLogin($this->challengedUser($request));
    }

    public function store(
        Request $request,
        SecondFactor $secondFactor,
        TrustedDevices $trustedDevices,
        UserLoginLog $loginLog,
    ): RedirectResponse|TwoFactorLoginResponse {
        $user = $this->challengedUser($request);
        $request->validate(['code' => ['required', 'string', 'max:20']]);

        if (! $this->emailCodes->verify($user, $request->input('code'))) {
            return redirect()->route('email-code.show')
                ->withErrors(['code' => __('This code is wrong or has expired. Try again or ask for a new code.')]);
        }

        $request->session()->forget('login.id');
        $loginLog->useMethod(UserLoginLog::METHOD_EMAIL_CODE);
        $secondFactor->markVerified($user);
        $trustedDevices->trustIfRemembered($user);

        Auth::guard('web')->login($user, $request->session()->pull('login.remember', false));
        $request->session()->regenerate();

        return app(TwoFactorLoginResponse::class);
    }

    /**
     * User whose password was accepted in this session.
     */
    private function challengedUser(Request $request): User
    {
        $user = User::find($request->session()->get('login.id'));

        if (! $user?->hasEmailCodesEnabled()) {
            throw new HttpResponseException(redirect()->route('login'));
        }

        return $user;
    }
}
