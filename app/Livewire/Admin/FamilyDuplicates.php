<?php

namespace App\Livewire\Admin;

use App\Models\Family;
use App\Models\FamilyDuplicateDismissal;
use App\Services\FamilyDuplicateService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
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
        $service->merge($keepFamily, $removeFamily, $this->overrideFields);

        // Remove all pairs involving either merged family from the cache.
        $mergedIds = [$keepFamily->id, $removeFamily->id];
        $this->forgetPairs(fn (array $pair) => in_array($pair['familyA']['id'], $mergedIds, true)
            || in_array($pair['familyB']['id'], $mergedIds, true));

        $this->closeMerge();

        session()->flash('success', 'Les deux familles ont été fusionnées avec succès.');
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
            'requests' => $family->giftRequests->sortBy(fn ($r) => $r->season?->start_date)->map(fn ($r) => [
                'id' => $r->id,
                'season' => $r->season?->name ?? '—',
                'start_date' => $r->season?->start_date,
                'status' => $r->status,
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

        $dismissedCount = FamilyDuplicateDismissal::count();
        $dismissals = $this->showDismissed
            ? FamilyDuplicateDismissal::with(['familyA', 'familyB', 'user'])->latest()->get()
            : collect();

        return view('livewire.admin.family-duplicates', compact('pairs', 'modalPair', 'dismissedCount', 'dismissals'));
    }
}
