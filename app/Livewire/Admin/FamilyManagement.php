<?php

namespace App\Livewire\Admin;

use App\Livewire\Admin\Concerns\InsertsCommentTemplates;
use App\Models\AdminActionLog;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Models\Setting;
use App\Services\FamilyDeletionService;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class FamilyManagement extends Component
{
    use InsertsCommentTemplates, WithPagination;

    private const SORTABLE_COLUMNS = [
        'first_name',
        'last_name',
        'email',
        'phone',
    ];

    public ?Season $activeSeason = null;

    public string $search = '';

    public string $statusFilter = '';

    public string $sortBy = 'last_name';

    public string $sortDirection = 'asc';

    public array $predefinedRejectionMessages = [];

    /**
     * @var array<string, string> Exclusion reason being typed, keyed by family id
     */
    public array $exclusionReasons = [];

    /** Result of the last deletion, shown above the list as the family is no longer in it. */
    public string $deletionMessage = '';

    public bool $deletionIncomplete = false;

    public function mount(): void
    {
        $this->activeSeason = Season::getActive();
        $this->predefinedRejectionMessages = Setting::getValidationCommentTemplates();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function sort(string $column): void
    {
        if (! in_array($column, self::SORTABLE_COLUMNS, true)) {
            return;
        }

        if ($this->sortBy === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortBy = $column;
            $this->sortDirection = 'asc';
        }

        $this->resetPage();
    }

    public function insertExclusionTemplate(string $familyId, string $messageKey): void
    {
        $template = $this->resolveTemplateMessage($messageKey);
        if ($template === '') {
            return;
        }

        $this->exclusionReasons[$familyId] = $this->appendTemplateMessage($this->exclusionReasons[$familyId] ?? '', $template);
        $this->resetErrorBag(self::exclusionReasonKey($familyId));
    }

    /**
     * @return bool Whether the action was applied
     */
    public function applyAction(string $familyId, string $action = ''): bool
    {
        $this->deletionMessage = '';

        return match ($action) {
            'reset_pending' => $this->resetToPending($familyId),
            'exclude' => $this->excludeFamily($familyId, (string) ($this->exclusionReasons[$familyId] ?? '')),
            'delete' => $this->deleteFamily($familyId),
            default => false,
        };
    }

    public static function exclusionReasonKey(string $familyId): string
    {
        return 'exclusionReasons.'.$familyId;
    }

    /**
     * Lock the family row and its active-season request (if any) for update. The season is locked first,
     * as the label printing does (Season::lockForNumbering()): a final rejection frees numbers and
     * rejects children, it must not deadlock with a print in progress.
     *
     * @return array{0: ?Family, 1: ?GiftRequest}
     */
    private function lockFamilyAndActiveRequest(string $familyId): array
    {
        if ($this->activeSeason) {
            Season::lockForNumbering($this->activeSeason->id);
        }

        $family = Family::lockForUpdate()->find($familyId);

        if (! $family || ! $this->activeSeason) {
            return [$family, null];
        }

        $request = GiftRequest::with('children')
            ->where('family_id', $family->id)
            ->where('season_id', $this->activeSeason->id)
            ->lockForUpdate()
            ->first();

        return [$family, $request];
    }

    private function resetToPending(string $familyId): bool
    {
        [$family, $request] = DB::transaction(function () use ($familyId) {
            [$family, $request] = $this->lockFamilyAndActiveRequest($familyId);

            if (! $family || (! $request && ! $family->isExcluded())) {
                return [null, null];
            }

            if ($request) {
                $request->setRelation('family', $family);
                $request->reopenWithChildren();
            } else {
                $family->clearExclusion();
            }

            return [$family, $request];
        });

        if (! $family instanceof Family) {
            return false;
        }

        $this->logAction(
            AdminActionLog::ACTION_FAMILY_STATUS_RESET,
            ($request ? 'Statut famille remis en attente: ' : 'Exclusion levée: ').$family->full_name,
            $family,
            $request
        );

        return true;
    }

    private function excludeFamily(string $familyId, string $reason): bool
    {
        $reason = trim($reason);

        if ($reason === '') {
            $this->addError(self::exclusionReasonKey($familyId), 'Un motif est obligatoire pour exclure une famille.');

            return false;
        }

        [$family, $request] = DB::transaction(function () use ($familyId, $reason) {
            [$family, $request] = $this->lockFamilyAndActiveRequest($familyId);

            if (! $family) {
                return [null, null];
            }

            if ($request) {
                $request->setRelation('family', $family);
                // Every child is finally rejected, printed cards included (numbers freed)
                $request->rejectFinally($reason);
            } else {
                $family->exclude($reason);
            }

            return [$family, $request];
        });

        if (! $family instanceof Family) {
            return false;
        }

        unset($this->exclusionReasons[$familyId]);

        $this->logAction(
            AdminActionLog::ACTION_FAMILY_EXCLUDED,
            'Famille exclue: '.$family->full_name.' — Motif: '.$reason,
            $family,
            $request
        );

        return true;
    }

    /**
     * Permanently delete the family and its requests of every season. Admin only: the page is also open to
     * the organizers.
     */
    private function deleteFamily(string $familyId): bool
    {
        abort_unless((bool) auth()->user()?->isAdmin(), 403);

        $family = Family::find($familyId);

        if (! $family) {
            return false;
        }

        $failedFiles = app(FamilyDeletionService::class)->delete($family);
        unset($this->exclusionReasons[$familyId]);

        AdminActionLog::record(AdminActionLog::ACTION_FAMILY_DELETED, 'Famille supprimée: '.$family->full_name);

        $this->deletionIncomplete = $failedFiles !== [];
        $this->deletionMessage = "La famille {$family->full_name} et toutes ses demandes ont été supprimées.";
        if ($this->deletionIncomplete) {
            $this->deletionMessage .= ' Ces fichiers n\'ont pas pu être supprimés : '.implode(', ', $failedFiles);
        }

        return true;
    }

    private function logAction(string $type, string $description, Family $family, ?GiftRequest $request): void
    {
        AdminActionLog::record($type, $description, $family->id, $request?->id);
    }

    public function render()
    {
        $query = Family::with(['giftRequests.season', 'giftRequests.children']);

        if ($this->statusFilter) {
            $query->where(function ($q) {
                $q->whereHas('giftRequests', function ($q) {
                    $q->where('status', $this->statusFilter);
                });

                if ($this->statusFilter === GiftRequest::STATUS_REJECTED_FINAL) {
                    $q->orWhereNotNull('excluded_at');
                }
            });
        }

        if ($this->search) {
            $search = '%'.trim($this->search).'%';
            $query->where(function ($q) use ($search) {
                $q->where('email', 'like', $search)
                    ->orWhere('first_name', 'like', $search)
                    ->orWhere('last_name', 'like', $search)
                    ->orWhere('phone', 'like', $search)
                    ->orWhere('street_name', 'like', $search)
                    ->orWhere('house_no', 'like', $search)
                    ->orWhere('postal_code', 'like', $search)
                    ->orWhere('city', 'like', $search)
                    ->orWhereHas('giftRequests.children', function ($q) use ($search) {
                        $q->where('first_name', 'like', $search);
                    });
            });
        }

        return view('livewire.admin.family-management', [
            'families' => $query->orderBy($this->sortBy, $this->sortDirection)->paginate(200),
            'canDelete' => (bool) auth()->user()?->isAdmin(),
            'statuses' => GiftRequest::statusLabels(),
        ]);
    }
}
