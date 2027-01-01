<?php

namespace App\Services;

use App\Models\Child;
use App\Models\Family;
use App\Models\FamilyDuplicateDismissal;
use App\Models\GiftRequest;
use App\Models\Season;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FamilyDuplicateService
{
    /** Minimum similarity score (%) for two families to be reported as potential duplicates. */
    public const DEFAULT_THRESHOLD = 55.0;

    /** Minimum similarity (0-1) of two first names for the children to be possibly the same child. */
    private const MIN_CHILD_NAME_SIMILARITY = 0.7;

    /** Maximum difference (years) of two birth years for the children to be possibly the same child. */
    private const MAX_CHILD_BIRTH_YEAR_GAP = 2;

    /**
     * Merge choice taking the exclusion state (excluded or not, with its reason) of the removed family.
     */
    public const EXCLUSION_FIELD = 'exclusion';

    /**
     * Labels of the family fields that a merge can take from the removed family.
     */
    public const MERGE_FIELD_LABELS = [
        'email' => 'Email',
        'first_name' => 'Prénom',
        'last_name' => 'Nom',
        'phone' => 'Téléphone',
        'street_name' => 'Rue',
        'house_no' => 'N° de rue',
        'postal_code' => 'Code postal',
        'city' => 'Ville',
    ];

    /**
     * Reason given to the active-season request finally rejected by a merge when the exclusion has none.
     */
    public const DEFAULT_EXCLUSION_REASON = 'Famille exclue';

    public const MERGE_REQUEST_REJECTED = 'request_rejected';

    public const MERGE_REQUEST_REOPENED = 'request_reopened';

    /**
     * Find all duplicate pairs sorted by descending score.
     * Returns a collection of arrays: ['familyA' => Family, 'familyB' => Family, 'score' => int, 'details' => array]
     * Pairs dismissed by an admin (FamilyDuplicateDismissal) are left out.
     */
    public function findDuplicates(float $threshold = self::DEFAULT_THRESHOLD): Collection
    {
        // Raise time limit for this expensive operation — it only runs on explicit admin request
        // and results are cached server-side by the Livewire component.
        set_time_limit(300);

        $families = Family::with(['giftRequests.children', 'giftRequests.season'])->get();
        $list = $families->values();
        $count = $list->count();
        $pairs = collect();
        $dismissed = FamilyDuplicateDismissal::dismissedPairKeys();

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 1; $j < $count; $j++) {
                $a = $list[$i];
                $b = $list[$j];

                if (isset($dismissed[FamilyDuplicateDismissal::pairKey($a->id, $b->id)])) {
                    continue;
                }

                $pair = $this->buildPair($a, $b);

                if ($pair['score'] >= $threshold) {
                    $pairs->push($pair);
                }
            }
        }

        return $pairs->sortByDesc('score')->values();
    }

    /**
     * Score one pair of families, in the same shape as the pairs of findDuplicates().
     */
    public function scorePair(Family $a, Family $b): array
    {
        $a->loadMissing('giftRequests.children');
        $b->loadMissing('giftRequests.children');

        return $this->buildPair($a, $b);
    }

    private function buildPair(Family $a, Family $b): array
    {
        $result = $this->score($a, $b);

        return [
            'familyA' => $a,
            'familyB' => $b,
            'score' => $result['score'],
            'details' => $result['details'],
        ];
    }

    /**
     * Compute similarity score (0-100) between two families.
     */
    public function score(Family $a, Family $b): array
    {
        $details = [];
        $total = 0.0;
        $max = 0.0;

        // Last name (25 pts)
        $max += 25;
        $s = $this->similarityRatioSwap($a->last_name, $b->last_name, $b->first_name);
        $pts = round($s * 25, 1);
        $details['last_name'] = $pts;
        $total += $pts;

        // First name (15 pts)
        $max += 15;
        $s = $this->similarityRatioSwap($a->first_name, $b->first_name, $b->last_name);
        $pts = round($s * 15, 1);
        $details['first_name'] = $pts;
        $total += $pts;

        // Street name (10 pts)
        $max += 10;
        $s = $this->similarityRatio($a->street_name, $b->street_name);
        $pts = round($s * 10, 1);
        $details['street_name'] = $pts;
        $total += $pts;

        // Postal code (10 pts – exact)
        $max += 10;
        $pts = ($a->postal_code && $a->postal_code === $b->postal_code) ? 10.0 : 0.0;
        $details['postal_code'] = $pts;
        $total += $pts;

        // City (5 pts)
        $max += 5;
        $s = $this->similarityRatio($a->city, $b->city);
        $pts = round($s * 5, 1);
        $details['city'] = $pts;
        $total += $pts;

        // Phone (10 pts – normalised exact)
        $max += 10;
        $phoneA = $this->normalizePhone($a->phone ?? '');
        $phoneB = $this->normalizePhone($b->phone ?? '');
        $pts = ($phoneA && $phoneB && $phoneA === $phoneB) ? 10.0 : 0.0;
        $details['phone'] = $pts;
        $total += $pts;

        // Children similarity (35 pts)
        $max += 35;
        $pts = round($this->childrenScore($a, $b) * 35, 1);
        $details['children'] = $pts;
        $total += $pts;

        $score = $max > 0 ? round(($total / $max) * 100, 1) : 0;

        return ['score' => $score, 'details' => $details];
    }

    /**
     * Score children overlap between 0 and 1: best overlap between one request of each family.
     * Seasons are never mixed: the name and birth year of a child may be written differently from one
     * season to the next, and would count as another child.
     */
    private function childrenScore(Family $a, Family $b): float
    {
        $best = 0.0;

        foreach ($a->giftRequests as $requestA) {
            foreach ($b->giftRequests as $requestB) {
                $best = max($best, $this->childrenOverlap($requestA->children, $requestB->children));
            }
        }

        return $best;
    }

    /**
     * Share (0-1) of the children of the largest list found in the other one.
     *
     * @param  Collection<int, Child>  $childrenA
     * @param  Collection<int, Child>  $childrenB
     */
    private function childrenOverlap(Collection $childrenA, Collection $childrenB): float
    {
        if ($childrenA->isEmpty() || $childrenB->isEmpty()) {
            return 0.0;
        }

        $matched = 0;
        $usedB = [];

        foreach ($childrenA as $ca) {
            $bestMatch = -1;
            $bestScore = 0.0;

            foreach ($childrenB as $idx => $cb) {
                if (in_array($idx, $usedB)) {
                    continue;
                }

                $s = $this->childSimilarity($ca, $cb);
                if ($s > $bestScore) {
                    $bestScore = $s;
                    $bestMatch = $idx;
                }
            }

            if ($bestScore >= 0.6) {
                $matched++;
                $usedB[] = $bestMatch;
            }
        }

        return $matched / max($childrenA->count(), $childrenB->count());
    }

    /**
     * Similarity of two children between 0 and 1. Different first names or distant birth years are
     * never the same child, whatever the other criteria.
     */
    private function childSimilarity(Child $a, Child $b): float
    {
        $nameSimilarity = $this->childNameSimilarity($a->first_name, $b->first_name);

        if ($nameSimilarity < self::MIN_CHILD_NAME_SIMILARITY) {
            return 0.0;
        }

        $birthYearGap = $a->birth_year && $b->birth_year ? abs($a->birth_year - $b->birth_year) : null;

        if ($birthYearGap !== null && $birthYearGap > self::MAX_CHILD_BIRTH_YEAR_GAP) {
            return 0.0;
        }

        // First name (60%)
        $score = 0.6 * $nameSimilarity;

        // Birth year (30%)
        $score += match ($birthYearGap) {
            0 => 0.3,
            1 => 0.15,
            default => 0.0,
        };

        // Gender (10%)
        if ($a->gender && $b->gender && $a->gender === $b->gender) {
            $score += 0.1;
        }

        return $score;
    }

    /**
     * Similarity of two first names between 0 and 1. A name whose words are all in the other one is
     * the same name: families sometimes add the last name or a remark ("Ema" / "Ema Martin").
     */
    private function childNameSimilarity(?string $a, ?string $b): float
    {
        $wordsA = $this->words($a);
        $wordsB = $this->words($b);

        if ($wordsA !== [] && $wordsB !== []
            && (array_diff($wordsA, $wordsB) === [] || array_diff($wordsB, $wordsA) === [])) {
            return 1.0;
        }

        return $this->similarityRatio($a, $b);
    }

    /**
     * @return array<int, string>
     */
    private function words(?string $text): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', $this->normalizeText($text), -1, PREG_SPLIT_NO_EMPTY);
    }

    private function similarityRatioSwap(?string $a1, ?string $b1, ?string $b2): float
    {
        return max($this->similarityRatio($a1, $b1), $this->similarityRatio($a1, $b2));
    }

    /**
     * Similarity ratio between two strings (0–1) using similar_text.
     * Inputs are normalised before comparison (normalizeText()).
     */
    private function similarityRatio(?string $a, ?string $b): float
    {
        $a = $this->normalizeText($a);
        $b = $this->normalizeText($b);

        if ($a === '' && $b === '') {
            return 1.0;
        }
        if ($a === '' || $b === '') {
            return 0.0;
        }
        similar_text($a, $b, $percent);

        return $percent / 100.0;
    }

    /**
     * Trimmed, lowercase text without accents.
     */
    private function normalizeText(?string $text): string
    {
        $text = mb_strtolower(trim($text ?? ''));

        return preg_replace('/\p{M}/u', '', \Normalizer::normalize($text, \Normalizer::FORM_D));
    }

    /**
     * Normalize a phone number to 10 local digits.
     */
    private function normalizePhone(string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', $phone);
        if (str_starts_with($digits, '0041')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '41') && strlen($digits) === 11) {
            $digits = '0'.substr($digits, 2);
        }

        return (strlen($digits) === 10 && str_starts_with($digits, '0')) ? $digits : null;
    }

    /**
     * Merge familyB into familyA.
     * The kept family keeps its own exclusion state unless EXCLUSION_FIELD is chosen; its active-season
     * request then follows that state (alignActiveRequestWithExclusion()).
     *
     * @param  array<int, string>  $chosenFields  Fields to take from familyB (email, first_name, …, EXCLUSION_FIELD)
     * @return string|null What the merge did to the active-season request (see alignActiveRequestWithExclusion())
     */
    public function merge(Family $keepFamily, Family $removeFamily, array $chosenFields = []): ?string
    {
        return DB::transaction(function () use ($keepFamily, $removeFamily, $chosenFields) {
            // Same lock order as the label printing: a final rejection frees numbers
            $activeSeason = Season::getActive();
            if ($activeSeason) {
                Season::lockForNumbering($activeSeason->id);
            }

            // Apply chosen fields on the kept family (saved once the removed family is deleted)
            foreach (array_keys(self::MERGE_FIELD_LABELS) as $field) {
                if (in_array($field, $chosenFields)) {
                    $keepFamily->$field = $removeFamily->$field;
                }
            }
            if (in_array(self::EXCLUSION_FIELD, $chosenFields, true)) {
                $keepFamily->excluded_at = $removeFamily->excluded_at;
                $keepFamily->exclusion_reason = $removeFamily->exclusion_reason;
            }

            // Re-assign gift requests from the removed family
            foreach ($removeFamily->giftRequests()->with('children')->get() as $removeRequest) {
                $existingRequest = $keepFamily->giftRequests()
                    ->where('season_id', $removeRequest->season_id)
                    ->first();

                if ($existingRequest) {
                    // Season conflict: move children to the existing request, then delete the duplicate request
                    $removeRequest->children()->update(['gift_request_id' => $existingRequest->id]);
                    $removeRequest->delete();
                } else {
                    // Simply re-assign the request
                    $removeRequest->family_id = $keepFamily->id;
                    $removeRequest->save();
                }
            }

            // Deleted before saving the kept family, which may take its email (unique)
            $removeFamily->delete();
            $keepFamily->save();

            return $activeSeason ? $this->alignActiveRequestWithExclusion($keepFamily, $activeSeason) : null;
        });
    }

    /**
     * Make the active-season request of the merged family follow its exclusion state:
     * - excluded: the request is finally rejected (every child refused, numbers freed), the exclusion
     *   keeps its date and reason; an already finally rejected request gets the children moved into
     *   it refused too;
     * - not excluded: a finally rejected request goes back to family validation, as "Lever l'exclusion".
     *
     * @return string|null MERGE_REQUEST_REJECTED / MERGE_REQUEST_REOPENED, null when nothing changed
     */
    private function alignActiveRequestWithExclusion(Family $family, Season $season): ?string
    {
        $request = GiftRequest::with('children')
            ->where('family_id', $family->id)
            ->where('season_id', $season->id)
            ->lockForUpdate()
            ->first();

        if (! $request) {
            return null;
        }

        $request->setRelation('family', $family);
        $isFinal = $request->status === GiftRequest::STATUS_REJECTED_FINAL;

        if ($family->isExcluded() && $isFinal) {
            $request->releaseFinalRejection();

            return null;
        }

        if ($family->isExcluded()) {
            $excludedAt = $family->excluded_at;
            $request->rejectFinally($family->exclusion_reason ?: self::DEFAULT_EXCLUSION_REASON);
            $family->forceFill(['excluded_at' => $excludedAt])->save();

            return self::MERGE_REQUEST_REJECTED;
        }

        if ($isFinal) {
            $request->reopenWithChildren();

            return self::MERGE_REQUEST_REOPENED;
        }

        return null;
    }
}
