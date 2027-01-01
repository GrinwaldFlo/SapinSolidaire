<?php

namespace App\Livewire\Admin;

use App\Models\AdminActionLog;
use App\Models\Family;
use App\Models\FamilyDuplicateDismissal;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Services\FamilyDuplicateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class FamilyDuplicates extends Component
{
    public bool $loading = false;

    // Merge modal state
    public bool $showMergeModal = false;

    public ?string $familyAId = null;

    public ?string $familyBId = null;

    public ?array $currentPair = null;

    /** Which family to keep: 'A' or 'B' */
    public string $keepSide = 'A';

    /**
     * Fields where the user wants to take the value from the OTHER family (not the kept one).
     * e.g. ['email', 'phone'] means use familyB's email and phone when keeping A.
     */
    public array $overrideFields = [];

    public float $threshold = FamilyDuplicateService::DEFAULT_THRESHOLD;

    /** Whether the list of ignored pairs is unfolded. */
    public bool $showDismissed = false;

    public function mount(): void
    {
        // Do not auto-run to avoid slow page load
    }

    private function pairsCacheKey(): string
    {
        return 'family_pairs_'.$this->getId();
    }

    private function modalCacheKey(): string
    {
        return 'merge_modal_'.$this->getId();
    }

    public function scan(): void
    {
        $this->loading = true;
        $service = app(FamilyDuplicateService::class);
        $rawPairs = $service->findDuplicates($this->threshold);

        // Cache the full pairs collection server-side to keep the Livewire payload small.
        $pairs = $rawPairs->map(fn (array $pair) => $this->serializePair($pair))->values()->all();

        $this->storePairs($pairs);
        $this->loading = false;
    }

    public function openMerge(string $familyAId, string $familyBId): void
    {
        $this->familyAId = $familyAId;
        $this->familyBId = $familyBId;

        $familyA = Family::with(['giftRequests.children', 'giftRequests.season'])->findOrFail($familyAId);
        $familyB = Family::with(['giftRequests.children', 'giftRequests.season'])->findOrFail($familyBId);

        // Cache the full family data for the modal so render() does not re-query on every interaction.
        Cache::put($this->modalCacheKey(), [
            'familyA' => $this->serializeFamilyFull($familyA),
            'familyB' => $this->serializeFamilyFull($familyB),
        ], now()->addMinutes(30));

        // Store only scalar fields in Livewire state to stay under payload limits.
        $this->currentPair = [
            'familyA' => $this->serializeFamilyLight($familyA),
            'familyB' => $this->serializeFamilyLight($familyB),
        ];

        // Default: keep the family that participated in the most recent season.
        $newestA = $familyA->giftRequests->filter(fn ($r) => $r->season)->max(fn ($r) => $r->season->start_date);
        $newestB = $familyB->giftRequests->filter(fn ($r) => $r->season)->max(fn ($r) => $r->season->start_date);

        if ($newestA !== null && $newestB !== null) {
            $this->keepSide = $newestA >= $newestB ? 'A' : 'B';
        } elseif ($newestA !== null) {
            $this->keepSide = 'A';
        } elseif ($newestB !== null) {
            $this->keepSide = 'B';
        } else {
            $this->keepSide = 'A';
        }

        $this->overrideFields = [];
        $this->showMergeModal = true;
    }

    public function closeMerge(): void
    {
        Cache::forget($this->modalCacheKey());
        $this->showMergeModal = false;
        $this->currentPair = null;
        $this->familyAId = null;
        $this->familyBId = null;
    }

    public function confirmMerge(): void
    {
        $keepFamily = $this->keepSide === 'A'
            ? Family::findOrFail($this->familyAId)
            : Family::findOrFail($this->familyBId);

        $removeFamily = $this->keepSide === 'A'
            ? Family::findOrFail($this->familyBId)
            : Family::findOrFail($this->familyAId);

        $service = app(FamilyDuplicateService::class);
        // Written before the merge, which changes the kept family and deletes the other one
        $summary = $this->mergeLogDescription($keepFamily, $removeFamily);

        $requestOutcome = DB::transaction(function () use ($service, $keepFamily, $removeFamily, $summary) {
            $outcome = $service->merge($keepFamily, $removeFamily, $this->overrideFields);
            AdminActionLog::record(AdminActionLog::ACTION_FAMILY_MERGED, $summary, $keepFamily->id);
            $this->logMergeOutcome($outcome, $keepFamily->fresh());

            return $outcome;
        });

        // Remove all pairs involving either merged family from the cache.
        $mergedIds = [$keepFamily->id, $removeFamily->id];
        $this->forgetPairs(fn (array $pair) => in_array($pair['familyA']['id'], $mergedIds, true)
            || in_array($pair['familyB']['id'], $mergedIds, true));

        $this->closeMerge();

        session()->flash('success', 'Les deux familles ont été fusionnées avec succès.'.match ($requestOutcome) {
            FamilyDuplicateService::MERGE_REQUEST_REJECTED => ' La famille étant exclue, sa demande de la saison active a été refusée définitivement.',
            FamilyDuplicateService::MERGE_REQUEST_REOPENED => ' La famille n\'étant plus exclue, sa demande de la saison active a été remise en attente.',
            default => '',
        });
    }

    /**
     * Both families as they are before the merge, and the values taken from the removed one.
     */
    private function mergeLogDescription(Family $keepFamily, Family $removeFamily): string
    {
        $describe = fn (Family $family) => "{$family->full_name} ({$family->email})";
        $labels = [...FamilyDuplicateService::MERGE_FIELD_LABELS, FamilyDuplicateService::EXCLUSION_FIELD => 'Exclusion'];
        $takenFields = array_intersect_key($labels, array_flip($this->overrideFields));

        return "Familles fusionnées: {$describe($removeFamily)} supprimée, {$describe($keepFamily)} conservée"
            .($takenFields === [] ? '' : ' (repris de la famille supprimée: '.implode(', ', $takenFields).')');
    }

    /**
     * Log the change the merge made to the active-season request (final rejection or reopening).
     */
    private function logMergeOutcome(?string $requestOutcome, ?Family $family): void
    {
        if ($requestOutcome === null || ! $family) {
            return;
        }

        $request = $family->giftRequests()->where('season_id', Season::getActive()?->id)->first();

        [$type, $summary] = $requestOutcome === FamilyDuplicateService::MERGE_REQUEST_REJECTED
            ? [AdminActionLog::ACTION_FAMILY_EXCLUDED, 'Fusion de doublons, famille exclue: demande refusée définitivement']
            : [AdminActionLog::ACTION_FAMILY_STATUS_RESET, 'Fusion de doublons, exclusion levée: demande remise en attente'];

        AdminActionLog::record($type, $summary.': '.$family->full_name, $family->id, $request?->id);
    }

    /**
     * What the merge will do, from the cached modal data and the current choices: exclusion state of
     * the merged family and change of its active-season request (see FamilyDuplicateService::merge()).
     *
     * @return array{excluded: bool, exclusion_reason: ?string, rejects_request: bool, reopens_request: bool, family_number: ?int, printed_children: array<int, array<string, mixed>>}
     */
    private function mergeOutcome(array $keptFamily, array $removedFamily): array
    {
        $source = in_array(FamilyDuplicateService::EXCLUSION_FIELD, $this->overrideFields, true) ? $removedFamily : $keptFamily;
        $activeKept = collect($keptFamily['requests'])->firstWhere('is_active_season', true);
        $activeRemoved = collect($removedFamily['requests'])->firstWhere('is_active_season', true);
        // On a season conflict the children are moved into the kept family's request
        $target = $activeKept ?? $activeRemoved;
        $isFinal = ($target['status'] ?? null) === GiftRequest::STATUS_REJECTED_FINAL;
        $excluded = (bool) ($source['excluded'] ?? false);

        return [
            'excluded' => $excluded,
            'exclusion_reason' => $source['exclusion_reason'] ?? null,
            'rejects_request' => $target !== null && $excluded && ! $isFinal,
            'reopens_request' => $target !== null && ! $excluded && $isFinal,
            'family_number' => $target['family_number'] ?? null,
            'printed_children' => array_merge($activeKept['printed_children'] ?? [], $activeRemoved['printed_children'] ?? []),
        ];
    }

    /**
     * Mark a pair as not a duplicate: it is stored and left out of every later scan.
     * Only a pair of the current scan results can be dismissed (ids come from the browser).
     */
    public function dismissPair(string $familyAId, string $familyBId): void
    {
        $key = FamilyDuplicateDismissal::pairKey($familyAId, $familyBId);
        $isScannedPair = fn (array $pair) => FamilyDuplicateDismissal::pairKey($pair['familyA']['id'], $pair['familyB']['id']) === $key;

        if (! collect(Cache::get($this->pairsCacheKey(), []))->contains($isScannedPair)) {
            return;
        }

        FamilyDuplicateDismissal::dismiss($familyAId, $familyBId, auth()->id());
        $this->forgetPairs($isScannedPair);
    }

    /**
     * "Ignorer" from the merge modal: dismiss the pair shown in the modal and close it.
     */
    public function dismissCurrentPair(): void
    {
        if ($this->familyAId !== null && $this->familyBId !== null) {
            $this->dismissPair($this->familyAId, $this->familyBId);
        }

        $this->closeMerge();
    }

    /**
     * Undo an "Ignorer": the pair is proposed again, right away in the current results
     * when it still reaches the threshold, otherwise at the next scan.
     */
    public function restorePair(string $dismissalId): void
    {
        $dismissal = FamilyDuplicateDismissal::with(['familyA.giftRequests.season', 'familyB.giftRequests.season'])
            ->find($dismissalId);

        if ($dismissal === null) {
            return;
        }

        $dismissal->delete();

        $pairs = Cache::get($this->pairsCacheKey());
        if ($pairs === null) {
            return;
        }

        $pair = app(FamilyDuplicateService::class)->scorePair($dismissal->familyA, $dismissal->familyB);
        if ($pair['score'] < $this->threshold) {
            return;
        }

        $pairs[] = $this->serializePair($pair);
        $this->storePairs(collect($pairs)->sortByDesc('score')->values()->all());
    }

    /**
     * Pair of the service (families as models) as stored in the scan results cache.
     */
    private function serializePair(array $pair): array
    {
        return [
            'familyA' => $this->serializeFamilyLight($pair['familyA']),
            'familyB' => $this->serializeFamilyLight($pair['familyB']),
            'score' => $pair['score'],
            'details' => $pair['details'],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $pairs
     */
    private function storePairs(array $pairs): void
    {
        Cache::put($this->pairsCacheKey(), $pairs, now()->addHours(2));
    }

    /**
     * Remove from the cached scan results the pairs matching the callback.
     */
    private function forgetPairs(callable $matches): void
    {
        $pairs = Cache::get($this->pairsCacheKey());

        if ($pairs === null) {
            return;
        }

        $this->storePairs(array_values(array_filter($pairs, fn (array $pair) => ! $matches($pair))));
    }

    /** Minimal data stored in $pairs to keep Livewire payload small. */
    private function serializeFamilyLight(Family $family): array
    {
        // Load seasons if not already eager-loaded
        if (! $family->relationLoaded('giftRequests')) {
            $family->load('giftRequests.season');
        }

        $seasons = $family->giftRequests
            ->filter(fn ($r) => $r->season !== null)
            ->sortBy(fn ($r) => $r->season->start_date)
            ->map(fn ($r) => $r->season->name)
            ->unique()
            ->values()
            ->toArray();

        return [
            'id' => $family->id,
            'first_name' => $family->first_name,
            'last_name' => $family->last_name,
            'email' => $family->email,
            'phone' => $family->formatted_phone,
            'street_name' => $family->street_name,
            'house_no' => $family->house_no,
            'postal_code' => $family->postal_code,
            'city' => $family->city,
            'seasons' => $seasons,
        ];
    }

    /** Full data used only inside the merge modal (loaded on demand). */
    private function serializeFamilyFull(Family $family): array
    {
        $activeSeasonId = Season::getActive()?->id;

        $seasons = $family->giftRequests
            ->filter(fn ($r) => $r->season !== null)
            ->sortBy(fn ($r) => $r->season->start_date)
            ->map(fn ($r) => $r->season->name)
            ->unique()
            ->values()
            ->toArray();

        return [
            'id' => $family->id,
            'email' => $family->email,
            'first_name' => $family->first_name,
            'last_name' => $family->last_name,
            'phone' => $family->formatted_phone,
            'street_name' => $family->street_name,
            'house_no' => $family->house_no,
            'postal_code' => $family->postal_code,
            'city' => $family->city,
            'seasons' => $seasons,
            'excluded' => $family->isExcluded(),
            'excluded_at' => $family->excluded_at?->format('d.m.Y'),
            'exclusion_reason' => $family->exclusion_reason,
            'requests' => $family->giftRequests->sortBy(fn ($r) => $r->season?->start_date)->map(fn (GiftRequest $r) => [
                'id' => $r->id,
                'season' => $r->season?->name ?? '—',
                'start_date' => $r->season?->start_date,
                'status' => $r->status,
                'status_label' => $r->status_label,
                'status_badge_class' => $r->status_badge_class,
                'is_active_season' => $r->season_id === $activeSeasonId,
                'family_number' => $r->family_number,
                'printed_children' => $r->childrenWithPrintedCard()->map(fn ($c) => [
                    'first_name' => $c->first_name,
                    'code' => $c->code,
                    'status_label' => $c->status_label,
                ])->all(),
                'children' => $r->children->map(fn ($c) => [
                    'first_name' => $c->first_name,
                    'birth_year' => $c->birth_year,
                    'gender' => $c->gender,
                ])->toArray(),
            ])->toArray(),
        ];
    }

    public function render()
    {
        $cachedPairs = Cache::get($this->pairsCacheKey());
        $pairs = $cachedPairs === null ? null : collect($cachedPairs);

        // Retrieve cached full family data — loaded once in openMerge(), not re-queried on every render.
        $modalPair = $this->showMergeModal
            ? Cache::get($this->modalCacheKey())
            : null;

        $mergeOutcome = $modalPair
            ? ($this->keepSide === 'A'
                ? $this->mergeOutcome($modalPair['familyA'], $modalPair['familyB'])
                : $this->mergeOutcome($modalPair['familyB'], $modalPair['familyA']))
            : null;

        $dismissedCount = FamilyDuplicateDismissal::count();
        $dismissals = $this->showDismissed
            ? FamilyDuplicateDismissal::with(['familyA', 'familyB', 'user'])->latest()->get()
            : collect();

        return view('livewire.admin.family-duplicates', compact('pairs', 'modalPair', 'mergeOutcome', 'dismissedCount', 'dismissals'));
    }
}
