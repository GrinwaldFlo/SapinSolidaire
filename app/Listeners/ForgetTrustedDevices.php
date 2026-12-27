<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\TrustedDevices;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

class ForgetTrustedDevices
{
    public function __construct(private TrustedDevices $trustedDevices) {}

    public function handle(TwoFactorAuthenticationDisabled $event): void
    {
        if ($event->user instanceof User) {
            $this->trustedDevices->forgetUnlessCodesRemain($event->user);
        }
    }
}
