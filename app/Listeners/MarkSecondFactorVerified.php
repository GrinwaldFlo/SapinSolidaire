<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use App\Services\UserLoginLog;
use Illuminate\Support\Facades\Auth;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * Passkey used or added, 2FA code (or recovery code) given at login, 2FA enabled with a first code.
 * After a code, the browser becomes a trusted device (a passkey does not need it).
 */
class MarkSecondFactorVerified
{
    public function __construct(
        private SecondFactor $secondFactor,
        private UserLoginLog $loginLog,
        private TrustedDevices $trustedDevices,
    ) {}

    public function handle(
        PasskeyRegistered|PasskeyVerified|TwoFactorAuthenticationConfirmed|ValidTwoFactorAuthenticationCodeProvided $event
    ): void {
        if (! $event->user instanceof User) {
            return;
        }

        if ($event instanceof PasskeyVerified) {
            $this->logPasskey($event->user);
        } elseif ($event instanceof ValidTwoFactorAuthenticationCodeProvided) {
            $this->loginLog->useMethod(UserLoginLog::METHOD_CODE);
        }

        $this->secondFactor->markVerified($event->user);

        if ($event instanceof TwoFactorAuthenticationConfirmed || $event instanceof ValidTwoFactorAuthenticationCodeProvided) {
            $this->trustedDevices->trust($event->user);
        }
    }

    private function logPasskey(User $user): void
    {
        if (! Auth::check()) {
            // The login follows in the same request
            $this->loginLog->useMethod(UserLoginLog::METHOD_PASSKEY);
        } elseif (! $this->secondFactor->isVerified($user)) {
            $this->loginLog->recordConfirmation($user);
        }
    }
}
