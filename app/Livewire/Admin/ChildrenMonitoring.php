<?php

namespace App\Livewire\Admin;

use App\Livewire\Admin\Concerns\ShowsFamilyModal;
use App\Models\AdminActionLog;
use App\Models\Child;
use App\Models\Season;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class ChildrenMonitoring extends Component
{
    use ShowsFamilyModal, WithPagination;

    private const SORTABLE_COLUMNS = [
        'first_name',
        'gender',
        'birth_year',
        'code',
        'gift',
        'status',
        'family_name',
    ];

    public $seasons;

    public ?string $selectedSeasonId = null;

    public string $statusFilter = '';

    public string $search = '';

    public string $sortBy = 'first_name';

    public string $sortDirection = 'asc';

    #[Locked]
    public ?string $editingGiftChildId = null;

    public string $giftDraft = '';

    public function mount(): void
    {
        $this->seasons = Season::orderByDesc('start_date')->get();
        $activeSeason = Season::getActive();
        $this->selectedSeasonId = $activeSeason?->id;
    }

    public function updatedSelectedSeasonId(): void
    {
        $this->resetPage();
    }

    public function updatedStatusFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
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

    public function editGift(string $childId): void
    {
        $this->ensureAdmin();

        $child = Child::find($childId);

        if (! $child) {
            return;
        }

        $this->resetErrorBag('giftDraft');
        $this->editingGiftChildId = $child->id;
        $this->giftDraft = $child->gift;
    }

    public function cancelGiftEdit(): void
    {
        $this->editingGiftChildId = null;
        $this->giftDraft = '';
        $this->resetErrorBag('giftDraft');
    }

    public function saveGift(): void
    {
        $this->ensureAdmin();

        $this->giftDraft = trim($this->giftDraft);

        $this->validate(
            ['giftDraft' => ['required', 'string', 'max:255']],
            [
                'giftDraft.required' => 'Le cadeau est obligatoire.',
                'giftDraft.max' => 'Le cadeau ne peut pas dépasser 255 caractères.',
            ]
        );

        $child = $this->editingGiftChildId
            ? Child::with('giftRequest.family')->find($this->editingGiftChildId)
            : null;

        if (! $child) {
            $this->cancelGiftEdit();

            return;
        }

        $previousGift = $child->gift;
        $newGift = $this->giftDraft;

        if ($newGift !== $previousGift) {
            $child->update(['gift' => $newGift]);

            $family = $child->giftRequest?->family;

            AdminActionLog::record(
                AdminActionLog::ACTION_GIFT_UPDATED,
                sprintf(
                    'Cadeau modifié pour %s%s%s : « %s » → « %s »',
                    $child->first_name,
                    $child->code ? ' ('.$child->code.')' : '',
                    $family ? ', famille '.$family->last_name : '',
                    $previousGift,
                    $newGift
                ),
                $family?->id,
                $child->gift_request_id,
                $child->id,
            );
        }

        $this->cancelGiftEdit();
    }

    /**
     * Send a refused child of the current season back to the validation queue.
     */
    public function resetRejectedChild(string $childId): void
    {
        $this->ensureAdmin();

        $child = $this->updateActiveSeasonChild(
            $childId,
            [Child::STATUS_REJECTED],
            fn (Child $child) => $child->resetToPending()
        );

        if ($child) {
            $this->logChildStatusChange(
                $child,
                AdminActionLog::ACTION_CHILD_STATUS_RESET,
                'Statut enfant remis à valider'
            );
        }
    }

    /**
     * Undo the last distribution step of a child of the current season:
     * received -> printed, given -> received.
     */
    public function revertDistributionStatus(string $childId): void
    {
        $this->ensureAdmin();

        $previousLabel = null;

        $child = $this->updateActiveSeasonChild(
            $childId,
            array_keys(Child::REVERTIBLE_DISTRIBUTION_STATUSES),
            function (Child $child) use (&$previousLabel) {
                $previousLabel = $child->status_label;
                $child->setStatus($child->previousDistributionStatus());
            }
        );

        if ($child) {
            $this->logChildStatusChange(
                $child,
                AdminActionLog::ACTION_CHILD_STATUS_REVERTED,
                'Statut enfant remis de « '.$previousLabel.' » à « '.$child->status_label.' »'
            );
        }
    }

    /**
     * Apply a status change to a child of the active season, under a row lock,
     * only while it still has one of the given statuses.
     *
     * @param  array<int, string>  $statuses
     * @param  callable(Child): void  $apply
     */
    private function updateActiveSeasonChild(string $childId, array $statuses, callable $apply): ?Child
    {
        $activeSeasonId = Season::getActive()?->id;

        if (! $activeSeasonId) {
            return null;
        }

        return DB::transaction(function () use ($childId, $statuses, $activeSeasonId, $apply) {
            $child = Child::whereKey($childId)
                ->whereIn('status', $statuses)
                ->whereHas('giftRequest', fn ($q) => $q->where('season_id', $activeSeasonId))
                ->lockForUpdate()
                ->first();

            if ($child) {
                $apply($child);
            }

            return $child;
        });
    }

    /**
     * Log a child status change as « $summary : first name, famille last name ».
     */
    private function logChildStatusChange(Child $child, string $actionType, string $summary): void
    {
        $family = $child->giftRequest?->family;

        AdminActionLog::record(
            $actionType,
            $summary.' : '.$child->first_name.($family ? ', famille '.$family->last_name : ''),
            $family?->id,
            $child->gift_request_id,
            $child->id,
        );
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
    }

    /**
     * Children of the selected season matching the current filters and sort.
     * Columns are qualified with their table: sorting by family name joins
     * gift_requests and families, which share column names (status, ...).
     */
    private function childrenQuery(): Builder
    {
        $query = Child::with(['giftRequest.family', 'giftRequest.season'])
            ->whereHas('giftRequest', function ($q) {
                $q->where('gift_requests.season_id', $this->selectedSeasonId);
            });

        if ($this->statusFilter) {
            $query->where('children.status', $this->statusFilter);
        }

        if ($this->search) {
            $search = $this->search;
            $query->where(function ($q) use ($search) {
                $q->where('children.code', 'like', "%{$search}%")
                    ->orWhere('children.first_name', 'like', "%{$search}%")
                    ->orWhere('children.gift', 'like', "%{$search}%")
                    ->orWhereHas('giftRequest.family', function ($q) use ($search) {
                        $q->where('families.last_name', 'like', "%{$search}%");
                    });
            });
        }

        if ($this->sortBy === 'family_name') {
            $query->join('gift_requests', 'children.gift_request_id', '=', 'gift_requests.id')
                ->join('families', 'gift_requests.family_id', '=', 'families.id')
                ->orderBy('families.last_name', $this->sortDirection === 'desc' ? 'desc' : 'asc')
                ->select('children.*');
        } else {
            $column = in_array($this->sortBy, self::SORTABLE_COLUMNS, true) ? $this->sortBy : 'first_name';
            $query->orderBy('children.'.$column, $this->sortDirection === 'desc' ? 'desc' : 'asc');
        }

        return $query;
    }

    public function exportPdf()
    {
        if (! $this->selectedSeasonId) {
            return;
        }

        $season = $this->seasons->firstWhere('id', $this->selectedSeasonId);

        $children = $this->childrenQuery()->get();

        $statusLabels = ['' => 'Tous les statuts', ...Child::statusLabels()];

        $pdf = Pdf::loadView('pdf.monitoring-grid', [
            'children' => $children,
            'seasonName' => $season?->name ?? '—',
            'statusLabel' => $statusLabels[$this->statusFilter] ?? $this->statusFilter,
            'search' => $this->search,
        ]);

        $pdf->setPaper('a4');
        $pdf->setOption('margin-top', 15);
        $pdf->setOption('margin-bottom', 20);
        $pdf->setOption('margin-left', 10);
        $pdf->setOption('margin-right', 10);

        $filename = 'suivi-enfants-'.now()->format('Y-m-d-His').'.pdf';
        $path = 'exports/'.$filename;

        Storage::disk('local')->put($path, $pdf->output());

        return response()->streamDownload(
            fn () => print (Storage::disk('local')->get($path)),
            $filename
        );
    }

    public function render()
    {
        $children = collect();

        if ($this->selectedSeasonId) {
            $children = $this->childrenQuery()->paginate(200);
        }

        $isAdmin = (bool) auth()->user()?->isAdmin();
        $canChangeStatus = $isAdmin
            && $this->selectedSeasonId !== null
            && $this->selectedSeasonId === Season::getActive()?->id;

        return view('livewire.admin.children-monitoring', [
            'children' => $children,
            'canEditGift' => $isAdmin,
            'canChangeStatus' => $canChangeStatus,
            'statuses' => Child::statusLabels(),
        ]);
    }
}
