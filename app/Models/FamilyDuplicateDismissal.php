<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pair of families an admin marked as "not a duplicate" on the FamilyDuplicates page.
 * The pair is stored once, whatever the order of the two families (smaller id in family_a_id).
 */
class FamilyDuplicateDismissal extends Model
{
    use HasUuids;

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'family_a_id',
        'family_b_id',
        'user_id',
    ];

    /**
     * The two ids of a pair in storage order.
     *
     * @return array{0: string, 1: string}
     */
    public static function orderedIds(string $familyId, string $otherFamilyId): array
    {
        return strcmp($familyId, $otherFamilyId) <= 0
            ? [$familyId, $otherFamilyId]
            : [$otherFamilyId, $familyId];
    }

    /**
     * Key identifying a pair, independent of the order of the two families.
     */
    public static function pairKey(string $familyId, string $otherFamilyId): string
    {
        return implode('_', self::orderedIds($familyId, $otherFamilyId));
    }

    /**
     * Keys of every dismissed pair, as array keys for fast lookup.
     *
     * @return array<string, true>
     */
    public static function dismissedPairKeys(): array
    {
        return self::query()
            ->get(['family_a_id', 'family_b_id'])
            ->mapWithKeys(fn (self $dismissal) => [
                self::pairKey($dismissal->family_a_id, $dismissal->family_b_id) => true,
            ])
            ->all();
    }

    /**
     * Mark a pair as not a duplicate (idempotent).
     */
    public static function dismiss(string $familyId, string $otherFamilyId, ?string $userId = null): self
    {
        [$aId, $bId] = self::orderedIds($familyId, $otherFamilyId);

        return self::firstOrCreate(
            ['family_a_id' => $aId, 'family_b_id' => $bId],
            ['user_id' => $userId],
        );
    }

    public function familyA(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'family_a_id');
    }

    public function familyB(): BelongsTo
    {
        return $this->belongsTo(Family::class, 'family_b_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
