<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    use HasFactory, HasUuids;

    public const VISITOR = 'visitor';

    public const VALIDATOR = 'validator';

    public const FAMILY_VALIDATOR = 'validateFamily';

    public const ORGANIZER = 'organizer';

    public const RECEPTION = 'reception';

    public const ADMIN = 'admin';

    /**
     * Roles that must log in with a passkey or a 2FA code.
     */
    public const SECOND_FACTOR_ROLES = [self::ADMIN, self::ORGANIZER];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
    ];

    /**
     * Get users with this role.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withTimestamps();
    }
}
