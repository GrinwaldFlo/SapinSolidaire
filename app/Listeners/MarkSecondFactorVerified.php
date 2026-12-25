<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\SecondFactor;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\ValidTwoFactorAuthenticationCodeProvided;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Events\PasskeyVerified;

/**
 * Passkey used or added, 2FA code (or recovery code) given at login, 2FA enabled with a first code.
 */
class MarkSecondFactorVerified
{
    public function __construct(private SecondFactor $secondFactor) {}

    public function handle(
        PasskeyRegistered|PasskeyVerified|TwoFactorAuthenticationConfirmed|ValidTwoFactorAuthenticationCodeProvided $event
    ): void {
        if ($event->user instanceof User) {
            $this->secondFactor->markVerified($event->user);
        }
    }
}
