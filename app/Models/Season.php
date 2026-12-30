<?php

namespace App\Models;

use App\Support\FrenchDate;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class Season extends Model
{
    use HasFactory, HasUuids;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'start_date',
        'end_date',
        'modification_deadline',
        'max_gifts',
        'pickup_address',
        'family_limit_per_slot',
        'slot_duration_minutes',
        'responsible_name',
        'responsible_phone',
        'responsible_email',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'modification_deadline' => 'date',
        'max_gifts' => 'integer',
        'family_limit_per_slot' => 'integer',
        'slot_duration_minutes' => 'integer',
    ];

    /**
     * Get gift requests for this season.
     */
    public function giftRequests(): HasMany
    {
        return $this->hasMany(GiftRequest::class);
    }

    /**
     * Get children (gifts) requested for this season.
     */
    public function children(): HasManyThrough
    {
        return $this->hasManyThrough(Child::class, GiftRequest::class);
    }

    /**
     * Number of gifts counted against the season limit: every child except rejected ones.
     */
    public function countedGiftsCount(): int
    {
        return $this->children()
            ->whereNotIn('children.status', [Child::STATUS_REJECTED, Child::STATUS_REJECTED_FINAL])
            ->count();
    }

    /**
     * Check if the maximum number of gifts for the season is reached (never when no limit is set).
     */
    public function hasReachedMaxGifts(): bool
    {
        return $this->max_gifts !== null && $this->countedGiftsCount() >= $this->max_gifts;
    }

    /**
     * Check if a gift confirmation email (pickup slot) has already been sent to a family of the season:
     * the slots can then no longer be recalculated.
     */
    public function hasSentConfirmationEmails(): bool
    {
        return $this->children()->whereNotNull('children.confirmation_email_sent_at')->exists();
    }

    /**
     * Get pickup slots for this season.
     */
    public function pickupSlots(): HasMany
    {
        return $this->hasMany(PickupSlot::class);
    }

    /**
     * Check if the family with this email has a gift request in this season.
     */
    public function hasRequestFromEmail(string $email): bool
    {
        return $this->giftRequests()
            ->whereHas('family', fn ($query) => $query->where('email', $email))
            ->exists();
    }

    /**
     * Check if the season is currently active.
     */
    public function isActive(): bool
    {
        $today = now()->toDateString();

        // Compared as date strings: a date object compared with a string keeps its time (00:00:00)
        return $this->start_date->toDateString() <= $today && $this->end_date->toDateString() >= $today;
    }

    /**
     * Check if the season is in the future.
     */
    public function isFuture(): bool
    {
        return $this->start_date->toDateString() > now()->toDateString();
    }

    /**
     * Check if modifications are still allowed.
     */
    public function canModify(): bool
    {
        if (! $this->modification_deadline) {
            return true;
        }

        return now()->toDateString() <= $this->modification_deadline;
    }

    /**
     * Get the currently active season.
     */
    public static function getActive(): ?self
    {
        $today = now()->toDateString();

        return self::where('start_date', '<=', $today)
            ->where('end_date', '>=', $today)
            ->first();
    }

    /**
     * Lock the season row (inside a transaction) before any request or child row of the season: printing
     * and final rejection take their locks in this same order, so they wait for each other instead of
     * deadlocking, and two prints cannot take the same family number.
     */
    public static function lockForNumbering(string $seasonId): void
    {
        self::whereKey($seasonId)->lockForUpdate()->first();
    }

    /**
     * Human readable pickup date(s), e.g. "le samedi 12 décembre 2026"
     * or "entre le samedi 12 décembre 2026 et le dimanche 13 décembre 2026".
     */
    public function pickupDateText(): string
    {
        $slots = $this->pickupSlots()->orderBy('start_datetime')->get();

        $firstStart = $slots->first()?->start_datetime;
        $lastEnd = $slots->sortBy('end_datetime')->last()?->end_datetime;

        if (! $firstStart || ! $lastEnd) {
            return '';
        }

        if ($firstStart->toDateString() === $lastEnd->toDateString()) {
            return 'le '.FrenchDate::format($firstStart);
        }

        return sprintf(
            'entre le %s et le %s',
            FrenchDate::format($firstStart),
            FrenchDate::format($lastEnd)
        );
    }

    /**
     * Get the last season before this one in which families made a request.
     */
    public function previousWithRequests(): ?self
    {
        return self::where('start_date', '<', $this->start_date->toDateString())
            ->has('giftRequests')
            ->orderByDesc('start_date')
            ->first();
    }

    /**
     * Get the next upcoming season.
     */
    public static function getNextFuture(): ?self
    {
        return self::where('start_date', '>', now()->toDateString())
            ->orderBy('start_date')
            ->first();
    }
}
