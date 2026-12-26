<?php

namespace App\Services;

use App\Models\User;

/**
 * Logs a user out of every device, whatever the session driver: each session keeps the session version
 * the user had at login, and is closed by EnsureSessionNotRevoked once the version has changed.
 */
class UserSessions
{
    private const SESSION_KEY = 'auth.session_version';

    /**
     * The user just logged in.
     */
    public function start(User $user): void
    {
        session()->put(self::SESSION_KEY, (int) $user->session_version);
    }

    /**
     * A session opened before the versions existed has none: it counts as the initial version.
     */
    public function isRevoked(User $user): bool
    {
        return (int) session()->get(self::SESSION_KEY, 0) !== (int) $user->session_version;
    }

    public function revokeAll(User $user): void
    {
        // Without the token, "remember me" cannot open a new session either
        $user->forceFill(['remember_token' => null])->save();
        $user->increment('session_version');
    }
}
