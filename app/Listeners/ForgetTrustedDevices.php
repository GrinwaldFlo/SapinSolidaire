<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\TrustedDevices;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Passkeys\Events\PasskeyDeleted;

class ForgetTrustedDevices
{
    public function __construct(private TrustedDevices $trustedDevices) {}

    public function handle(TwoFactorAuthenticationDisabled|PasskeyDeleted $event): void
    {
        if ($event->user instanceof User) {
            $this->trustedDevices->forgetUnlessSecondFactorRemains($event->user);
        }
    }
}
