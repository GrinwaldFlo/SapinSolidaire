<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Closure;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;

class User extends Authenticatable implements PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, HasUuids, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'two_factor_secret',
        'two_factor_recovery_codes',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'email_code_confirmed_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    /**
     * Get the roles for this user.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class)->withTimestamps();
    }

    /**
     * Check if user has a specific role.
     */
    public function hasRole(string $roleName): bool
    {
        return $this->roles()->where('name', $roleName)->exists();
    }

    /**
     * Check if user has any of the given roles.
     */
    public function hasAnyRole(array $roleNames): bool
    {
        return $this->roles()->whereIn('name', $roleNames)->exists();
    }

    /**
     * Check if user is an admin.
     */
    public function isAdmin(): bool
    {
        return $this->hasRole(Role::ADMIN);
    }

    /**
     * Check if one of the roles requires a passkey or a 2FA code (RequireSecondFactor middleware).
     */
    public function requiresSecondFactor(): bool
    {
        return $this->hasAnyRole(Role::SECOND_FACTOR_ROLES);
    }

    /**
     * Check if the account has a passkey or an enabled 2FA (authenticator app or codes by email).
     */
    public function hasSecondFactor(): bool
    {
        return $this->usesCodes() || $this->hasPasskeysEnabled();
    }

    /**
     * Check if a code is asked after the password (authenticator app or email).
     */
    public function usesCodes(): bool
    {
        return $this->hasEnabledTwoFactorAuthentication() || $this->hasEmailCodesEnabled();
    }

    public function hasEmailCodesEnabled(): bool
    {
        return $this->email_code_confirmed_at !== null;
    }

    /**
     * Browsers where no second factor is asked (App\Services\TrustedDevices).
     */
    public function trustedDevices(): HasMany
    {
        return $this->hasMany(TrustedDevice::class);
    }

    /**
     * @param  Builder<User>  $query
     */
    public function scopeAdmins(Builder $query): void
    {
        $query->whereHas('roles', fn ($roles) => $roles->where('name', Role::ADMIN));
    }

    /**
     * Run a change that takes the admin role away from this user (role removed, account deleted), unless
     * no other admin would remain: nobody could then invite users or give the role back.
     *
     * @return bool False when refused, the change is then not run
     */
    public function withoutLosingLastAdmin(Closure $change): bool
    {
        return DB::transaction(function () use ($change): bool {
            // Role row locked: two admins cannot remove each other at the same time
            Role::where('name', Role::ADMIN)->lockForUpdate()->first();

            if ($this->isAdmin() && ! self::admins()->whereKeyNot($this->getKey())->exists()) {
                return false;
            }

            $change();

            return true;
        });
    }

    /**
     * Check if user is a validator.
     */
    public function isValidator(): bool
    {
        return $this->hasAnyRole([Role::VALIDATOR, Role::ADMIN]);
    }

    /**
     * Check if user is a family validator.
     */
    public function isFamilyValidator(): bool
    {
        return $this->hasAnyRole([Role::FAMILY_VALIDATOR, Role::ADMIN]);
    }

    /**
     * Check if user is an organizer.
     */
    public function isOrganizer(): bool
    {
        return $this->hasAnyRole([Role::ORGANIZER, Role::ADMIN]);
    }

    /**
     * Check if user is reception staff.
     */
    public function isReception(): bool
    {
        return $this->hasAnyRole([Role::RECEPTION, Role::ADMIN]);
    }

    /**
     * Assign a role to the user.
     */
    public function assignRole(string $roleName): void
    {
        $role = Role::where('name', $roleName)->first();

        if ($role && ! $this->hasRole($roleName)) {
            $this->roles()->attach($role);
        }
    }

    /**
     * Remove a role from the user.
     */
    public function removeRole(string $roleName): void
    {
        $role = Role::where('name', $roleName)->first();

        if ($role) {
            $this->roles()->detach($role);
        }
    }

    /**
     * Sync user roles.
     *
     * @return array{added: array<int, string>, removed: array<int, string>} Names of the roles that changed
     */
    public function syncRoles(array $roleNames): array
    {
        $roleIds = Role::whereIn('name', $roleNames)->pluck('id');
        $changes = $this->roles()->sync($roleIds);
        $names = fn (array $ids): array => Role::whereKey($ids)->orderBy('name')->pluck('name')->all();

        return ['added' => $names($changes['attached']), 'removed' => $names($changes['detached'])];
    }
}
