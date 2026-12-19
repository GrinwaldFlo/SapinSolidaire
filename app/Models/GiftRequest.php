<?php

namespace App\Models;

use App\Models\Concerns\HasStatusBadge;
use App\Services\NumberSequence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GiftRequest extends Model
{
    use HasFactory, HasStatusBadge, HasUuids;

    public const STATUS_PENDING = 'pending';

    public const STATUS_VALIDATED = 'validated';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REJECTED_FINAL = 'rejected_final';

    /**
     * Child statuses meaning the gift card has been printed.
     *
     * @var array<int, string>
     */
    public const PRINTED_CHILD_STATUSES = [
        Child::STATUS_PRINTED,
        Child::STATUS_RECEIVED,
        Child::STATUS_GIVEN,
    ];

    /**
     * Child statuses whose gift is ready to be picked up: a printed gift not yet marked received is
     * considered received (the family gets it anyway), so it needs a pickup slot and a confirmation email.
     *
     * @var array<int, string>
     */
    public const PICKUP_CHILD_STATUSES = [
        Child::STATUS_PRINTED,
        Child::STATUS_RECEIVED,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'family_id',
        'season_id',
        'family_number',
        'status',
        'status_changed_at',
        'rejection_comment',
        'proof_of_habitation_path',
        'pickup_slot_id',
        'slot_start_datetime',
        'slot_end_datetime',
        'request_complete_email_sent_at',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'family_number' => 'integer',
        'status_changed_at' => 'datetime',
        'slot_start_datetime' => 'datetime',
        'slot_end_datetime' => 'datetime',
        'request_complete_email_sent_at' => 'datetime',
    ];

    /**
     * Get the family for this request.
     */
    public function family(): BelongsTo
    {
        return $this->belongsTo(Family::class);
    }

    /**
     * Get the season for this request.
     */
    public function season(): BelongsTo
    {
        return $this->belongsTo(Season::class);
    }

    /**
     * Get the pickup slot for this request.
     */
    public function pickupSlot(): BelongsTo
    {
        return $this->belongsTo(PickupSlot::class);
    }

    /**
     * Get children for this request.
     */
    public function children(): HasMany
    {
        return $this->hasMany(Child::class);
    }

    /**
     * Submissions (creation / updates) of this request by the family.
     */
    public function submissionLogs(): HasMany
    {
        return $this->hasMany(FamilySubmissionLog::class);
    }

    /**
     * Give the family its number for the season (at print time): the smallest free number of the
     * season, filling gaps. Once assigned, the number never changes.
     */
    public function assignFamilyNumber(): int
    {
        if ($this->family_number !== null) {
            return $this->family_number;
        }

        return DB::transaction(function () {
            // Season lock: two prints cannot take the same number
            Season::lockForNumbering($this->season_id);
            $current = self::whereKey($this->id)->lockForUpdate()->value('family_number');

            if ($current === null) {
                $current = NumberSequence::firstFree(
                    self::where('season_id', $this->season_id)->whereNotNull('family_number')->pluck('family_number')
                );
                // toBase(): no updated_at bump, the Validation queue is ordered by updated_at
                self::whereKey($this->id)->toBase()->update(['family_number' => $current]);
            }

            $this->family_number = (int) $current;
            $this->syncOriginalAttribute('family_number');

            return $this->family_number;
        });
    }

    /**
     * Check if the request can be modified.
     */
    public function canModify(): bool
    {
        if (! $this->season->canModify()) {
            return false;
        }

        return in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_REJECTED,
            self::STATUS_VALIDATED,
        ]);
    }

    /**
     * Set status and update status_changed_at timestamp.
     */
    public function setStatus(string $status, ?string $comment = null): void
    {
        $this->status = $status;
        $this->status_changed_at = now();

        if ($comment !== null) {
            $this->rejection_comment = $comment;
        }

        $this->save();

        if ($status === self::STATUS_REJECTED_FINAL) {
            $this->family?->exclude($comment ?? $this->rejection_comment);
        }
    }

    /**
     * Requests of the season whose gifts are still distributed: a finally rejected family is left out
     * of the reception, the delivery, the setup listing, the pickup planning and the confirmation emails.
     */
    public function scopeInDistribution(Builder $query, Season $season): Builder
    {
        return $query->where('gift_requests.season_id', $season->id)
            ->where('gift_requests.status', '!=', self::STATUS_REJECTED_FINAL);
    }

    /**
     * Requests of the season in distribution with at least one received gift (gifts to deliver).
     */
    public function scopeWithReceivedGifts(Builder $query, Season $season): Builder
    {
        return $query->inDistribution($season)
            ->whereHas('children', fn (Builder $q) => $q->where('status', Child::STATUS_RECEIVED));
    }

    /**
     * Requests of the season in distribution with at least one gift to pick up (printed or received,
     * PICKUP_CHILD_STATUSES): they need a pickup slot and a confirmation email.
     */
    public function scopeWithGiftsToPickUp(Builder $query, Season $season): Builder
    {
        return $query->inDistribution($season)
            ->whereHas('children', fn (Builder $q) => $q->whereIn('status', self::PICKUP_CHILD_STATUSES));
    }

    /**
     * Requests of the season in distribution with at least one printed card (printed, received or given,
     * PRINTED_CHILD_STATUSES): the families to pick up plus those that already got their gifts.
     */
    public function scopeWithPrintedCards(Builder $query, Season $season): Builder
    {
        return $query->inDistribution($season)
            ->whereHas('children', fn (Builder $q) => $q->whereIn('status', self::PRINTED_CHILD_STATUSES));
    }

    /**
     * Children whose gift card is printed (printed, received, given): a final rejection cancels their card
     * and frees their code, so the admin is warned before confirming it.
     *
     * @return Collection<int, Child>
     */
    public function childrenWithPrintedCard(): Collection
    {
        return $this->children->filter->hasPrintedCard()->sortBy('child_number')->values();
    }

    /**
     * Finally reject the request: the family is excluded and every child is finally rejected,
     * printed gift cards included (see releaseFinalRejection()).
     */
    public function rejectFinally(string $comment): void
    {
        $this->setStatus(self::STATUS_REJECTED_FINAL, $comment);
        $this->releaseFinalRejection();
    }

    /**
     * Apply a final rejection to the children: each child not finally rejected yet becomes so, with the
     * request comment, whatever its status (printed, received and given included: the printed labels are
     * destroyed). Child numbers, codes, the family number and the pickup slot are freed: the next print
     * reuses the numbers (smallest free number), so no gap is left.
     * Call it inside a transaction, the season locked first (Season::lockForNumbering(), same lock order
     * as the label printing) and then the request row.
     */
    public function releaseFinalRejection(): void
    {
        $this->children()
            ->where('status', '!=', Child::STATUS_REJECTED_FINAL)
            ->update([
                'status' => Child::STATUS_REJECTED_FINAL,
                'status_changed_at' => now(),
                'rejection_comment' => $this->rejection_comment,
            ]);

        $this->children()
            ->where(fn (Builder $q) => $q->whereNotNull('child_number')->orWhereNotNull('code'))
            ->update(['child_number' => null, 'code' => null]);

        $this->forceFill([
            'family_number' => null,
            'pickup_slot_id' => null,
            'slot_start_datetime' => null,
            'slot_end_datetime' => null,
        ])->save();

        $this->unsetRelation('children');
    }

    /**
     * Finally rejected requests still holding what releaseFinalRejection() frees
     * (a child not finally rejected, a number, a code or a pickup slot).
     */
    public function scopeFinallyRejectedToRelease(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_REJECTED_FINAL)
            ->where(fn (Builder $q) => $q
                ->whereNotNull('family_number')
                ->orWhereNotNull('pickup_slot_id')
                ->orWhereNotNull('slot_start_datetime')
                ->orWhereHas('children', fn (Builder $c) => $c
                    ->where('status', '!=', Child::STATUS_REJECTED_FINAL)
                    ->orWhereNotNull('child_number')
                    ->orWhereNotNull('code')));
    }

    /**
     * Reset status to pending.
     */
    public function resetToPending(): void
    {
        $this->setStatus(self::STATUS_PENDING);
        $this->rejection_comment = null;
        $this->save();
    }

    /**
     * Send the request back to family validation with its children (printed gift cards keep their
     * status) and lift the family exclusion ("Remettre en attente" / "Lever l'exclusion").
     * Call it inside a transaction, the request row locked.
     */
    public function reopenWithChildren(): void
    {
        $this->resetToPending();
        $this->children->reject->hasPrintedCard()->each->resetToPending();
        $this->family?->clearExclusion();
    }

    /**
     * Whether every child still in the request (final rejections excluded) has its card printed.
     * Statuses in $alsoReady are treated as printed, e.g. validated children about to be printed.
     *
     * @param  array<int, string>  $alsoReady
     */
    public function hasAllChildrenPrinted(array $alsoReady = []): bool
    {
        $readyStatuses = array_merge(self::PRINTED_CHILD_STATUSES, $alsoReady);
        $children = $this->children->where('status', '!=', Child::STATUS_REJECTED_FINAL);

        return $children->isNotEmpty()
            && $children->every(fn (Child $child) => in_array($child->status, $readyStatuses, true));
    }

    /**
     * Whether the "request complete" mail is due: never sent and all children printed.
     *
     * @param  array<int, string>  $alsoReady
     */
    public function isRequestCompleteMailDue(array $alsoReady = []): bool
    {
        return $this->request_complete_email_sent_at === null
            && filled($this->family?->email)
            && $this->hasAllChildrenPrinted($alsoReady);
    }

    /**
     * Atomically stamp the "request complete" mail as sent. Returns false if it was already stamped.
     */
    public function markRequestCompleteMailSent(): bool
    {
        $now = now();
        $updated = static::whereKey($this->getKey())
            ->whereNull('request_complete_email_sent_at')
            ->update(['request_complete_email_sent_at' => $now]);

        if ($updated === 1) {
            $this->request_complete_email_sent_at = $now;
            $this->syncOriginalAttribute('request_complete_email_sent_at');
        }

        return $updated === 1;
    }
}
