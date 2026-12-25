<?php

namespace App\Services;

use App\Models\User;

/**
 * Second factor of the current session: a passkey or a 2FA code checked since the login.
 * Having one on the account is not enough, the password alone would still open a session.
 */
class SecondFactor
{
    private const SESSION_KEY = 'auth.second_factor_user_id';

    /**
     * The user just proved a second factor (or created the first one). Bound to the user, as the event
     * comes before the login itself.
     */
    public function markVerified(User $user): void
    {
        session()->put(self::SESSION_KEY, $user->getKey());
    }

    public function isVerified(User $user): bool
    {
        return session()->get(self::SESSION_KEY) === $user->getKey();
    }
}
