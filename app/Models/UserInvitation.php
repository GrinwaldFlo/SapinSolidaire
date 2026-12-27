<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Invitation of a staff member, sent by an admin (App\Services\UserInvitationService).
 */
class UserInvitation extends Model
{
    use HasUuids;

    /**
     * Number of days an invitation link stays valid, counted from its last sending.
     */
    public const VALIDITY_DAYS = 7;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'email',
        'token_hash',
        'roles',
        'invited_by_user_id',
        'expires_at',
    ];

    /**
     * @var array<int, string>
     */
    protected $hidden = ['token_hash'];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'roles' => 'array',
        'expires_at' => 'datetime',
    ];

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    /**
     * Give the invitation a new link (the previous one stops working) and restart its validity.
     *
     * @return string The token of the link, not stored
     */
    public function renewToken(): string
    {
        $token = Str::random(64);

        $this->token_hash = self::hashToken($token);
        $this->expires_at = now()->addDays(self::VALIDITY_DAYS);

        return $token;
    }

    /**
     * @param  Builder<UserInvitation>  $query
     */
    public function scopeValidToken(Builder $query, string $token): void
    {
        $query->where('token_hash', self::hashToken($token))->where('expires_at', '>', now());
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
