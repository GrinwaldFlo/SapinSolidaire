<?php

namespace App\Actions\Fortify;

use App\Services\EmailCodes;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use App\Services\UserLoginLog;
use Illuminate\Contracts\Auth\StatefulGuard;
use Laravel\Fortify\Actions\RedirectIfTwoFactorAuthenticatable;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Login step after the password: asks for a code (authenticator app, or email without one), except on a
 * trusted device.
 */
class RedirectToSecondFactorCode extends RedirectIfTwoFactorAuthenticatable
{
    public function __construct(
        StatefulGuard $guard,
        LoginRateLimiter $limiter,
        private TrustedDevices $trustedDevices,
        private SecondFactor $secondFactor,
        private EmailCodes $emailCodes,
        private UserLoginLog $loginLog,
    ) {
        parent::__construct($guard, $limiter);
    }

    public function handle($request, $next)
    {
        $user = $this->validateCredentials($request);

        if (! $user->usesCodes()) {
            return $next($request);
        }

        if ($this->trustedDevices->recognize($user)) {
            $this->loginLog->useMethod(UserLoginLog::METHOD_TRUSTED_DEVICE);
            $this->secondFactor->markVerified($user);

            return $next($request);
        }

        $response = $this->twoFactorChallengeResponse($request, $user);

        return $user->hasEnabledTwoFactorAuthentication() ? $response : $this->emailCodes->sendForLogin($user);
    }
}
