<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class EmailToken extends Model
{
    use HasFactory, HasUuids;

    /**
     * Number of days an access link stays valid, counted from its last request.
     */
    public const VALIDITY_DAYS = 4;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'email',
        'token',
        'expires_at',
        'funnel_steps',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'expires_at' => 'datetime',
        'funnel_steps' => 'array',
    ];

    /**
     * Check if the token is expired.
     */
    public function isExpired(): bool
    {
        return $this->expires_at < now();
    }

    /**
     * Check if the token is valid.
     */
    public function isValid(): bool
    {
        return ! $this->isExpired();
    }

    /**
     * Give the access token of the email: a still valid token is kept (same link) and its validity
     * restarts from now; otherwise a new token replaces the expired ones.
     */
    public static function createForEmail(string $email): self
    {
        $expiresAt = now()->addDays(self::VALIDITY_DAYS);

        $validToken = self::where('email', $email)
            ->where('expires_at', '>', now())
            ->latest('expires_at')
            ->first();

        if ($validToken !== null) {
            // Keeps funnel_steps: the link continues the same registration for the anonymous statistics
            $validToken->update(['expires_at' => $expiresAt]);
            self::where('email', $email)->whereKeyNot($validToken->getKey())->delete();

            return $validToken;
        }

        // Delete the expired tokens of this email (an expired link starts a new registration)
        self::where('email', $email)->delete();

        return self::create([
            'email' => $email,
            'token' => Str::random(64),
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * Find a valid token.
     */
    public static function findValidToken(string $token): ?self
    {
        return self::where('token', $token)
            ->where('expires_at', '>', now())
            ->first();
    }

    /**
     * Clean up expired tokens.
     */
    public static function cleanExpired(): int
    {
        return self::where('expires_at', '<', now())->delete();
    }
}
