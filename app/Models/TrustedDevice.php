<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Browser where the user already proved a second factor: the password is enough there (App\Services\TrustedDevices).
 */
class TrustedDevice extends Model
{
    use HasUuids;

    /**
     * Counted from the last login on the device.
     */
    public const VALIDITY_DAYS = 90;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'token_hash',
        'name',
        'last_used_at',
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
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  Builder<TrustedDevice>  $query
     */
    public function scopeValid(Builder $query): void
    {
        $query->where('expires_at', '>', now());
    }

    public static function cleanExpired(): int
    {
        return self::where('expires_at', '<=', now())->delete();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
