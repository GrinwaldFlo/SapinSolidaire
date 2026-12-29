<?php

namespace App\Services;

use App\Models\TrustedDevice;
use App\Models\User;
use App\Support\BrowserName;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Browsers that do not ask for the second factor (2FA code or passkey) again: a cookie holds a random token, only its hash is stored.
 * The trust ends TrustedDevice::VALIDITY_DAYS after the last login, or when the device is forgotten.
 */
class TrustedDevices
{
    /**
     * The user just proved a second factor in this browser.
     */
    public function trust(User $user): void
    {
        $device = $this->current($user);

        if ($device !== null) {
            $this->renew($device);

            return;
        }

        $token = Str::random(64);
        $this->renew($user->trustedDevices()->make([
            'token_hash' => TrustedDevice::hashToken($token),
            'name' => BrowserName::fromUserAgent(request()->userAgent()),
        ]), $token);
    }

    /**
     * Check if this browser is trusted by the user and, if so, restart its validity.
     */
    public function recognize(User $user): bool
    {
        $device = $this->current($user);

        if ($device === null) {
            return false;
        }

        $this->renew($device);

        return true;
    }

    public function current(User $user): ?TrustedDevice
    {
        $token = request()->cookie($this->cookieName($user));

        return is_string($token) && $token !== ''
            ? $user->trustedDevices()->valid()->where('token_hash', TrustedDevice::hashToken($token))->first()
            : null;
    }

    public function forgetAll(User $user): void
    {
        $user->trustedDevices()->delete();
    }

    /**
     * A second factor was removed: without any other, the devices must not stay trusted.
     */
    public function forgetUnlessSecondFactorRemains(User $user): void
    {
        if (! $user->hasSecondFactor()) {
            $this->forgetAll($user);
        }
    }

    private function renew(TrustedDevice $device, ?string $token = null): void
    {
        $device->fill([
            'last_used_at' => now(),
            'expires_at' => now()->addDays(TrustedDevice::VALIDITY_DAYS),
        ])->save();

        $name = $this->cookieName($device->user);
        // Secure, SameSite and domain: same configuration as the session cookie
        Cookie::queue($name, $token ?? request()->cookie($name), TrustedDevice::VALIDITY_DAYS * 24 * 60);
    }

    /**
     * One cookie per user: several users can trust the same browser.
     */
    private function cookieName(User $user): string
    {
        return 'trusted_device_'.substr(hash('sha256', $user->getKey()), 0, 16);
    }
}
