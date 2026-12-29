<?php

namespace App\Livewire\Admin;

use App\Livewire\Admin\Concerns\InvitesFamiliesToNewSeason;
use App\Livewire\Admin\Concerns\SendsRejectionEmail;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Services\AccessLinkReminderService;
use App\Services\SeasonService;
use App\Services\UnusedAccessLink;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Reminders of the active season, one tab per list:
 * - families and children waiting for a correction (status "Refusé"): the selected ones receive
 *   their correction request again, with their access link (valid 4 days from now);
 * - emails that requested an access link without registering a request: the selected ones
 *   receive a reminder with their access link (valid 4 days from now);
 * - families of the previous season, invited to ask for a gift again (InvitesFamiliesToNewSeason).
 * Plus a list of every family (all seasons), filtered on the seasons in which it made a request.
 */
class Reminders extends Component
{
    use InvitesFamiliesToNewSeason;
    use SendsRejectionEmail;

    public const LIST_REQUESTS = 'requests';

    public const LIST_CHILDREN = 'children';

    public const LIST_ACCESS_LINKS = 'access-links';

    public const LIST_NEW_SEASON = 'new-season';

    public const LIST_FAMILIES = 'families';

    public const TABS = [self::LIST_REQUESTS, self::LIST_CHILDREN, self::LIST_ACCESS_LINKS, self::LIST_NEW_SEASON, self::LIST_FAMILIES];

    #[Url]
    public string $tab = self::LIST_REQUESTS;

    /**
     * Selected ids per list (sent by the browser: only used to filter the server-side queries).
     *
     * @var array<int, string>
     */
    public array $selectedRequestIds = [];

    /**
     * @var array<int, string>
     */
    public array $selectedChildIds = [];

    /**
     * @var array<int, string>
     */
    public array $selectedEmails = [];

    /**
     * Seasons checked in the families tab: only families with a request in every one of them are listed.
     *
     * @var array<int, string>
     */
    public array $familySeasonIds = [];

    /**
     * Every season, most recent first (filters of the families tab).
     */
    #[Computed]
    public function seasons(): Collection
    {
        return Season::orderByDesc('start_date')->get();
    }

    /**
     * Families having a request in every checked season (every family when none is checked).
     */
    protected function familiesQuery(): Builder
    {
        return Family::withRequestInEverySeason($this->familySeasonIds)
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    /**
     * Active season, read again on every request (deadline or active season may change while the page is open).
     */
    #[Computed]
    public function activeSeason(): ?Season
    {
        return Season::getActive();
    }

    /**
     * Requests of the active season sent back to the family for a correction.
     */
    protected function rejectedRequestsQuery(): Builder
    {
        return GiftRequest::where('season_id', $this->activeSeason?->id)
            ->where('status', GiftRequest::STATUS_REJECTED);
    }

    /**
     * Children of the active season waiting for a correction (requests finally rejected excluded).
     */
    protected function rejectedChildrenQuery(): Builder
    {
        return Child::where('status', Child::STATUS_REJECTED)
            ->whereHas('giftRequest', fn (Builder $q) => $q
                ->where('season_id', $this->activeSeason?->id)
                ->where('status', '!=', GiftRequest::STATUS_REJECTED_FINAL));
    }

    /**
     * Only lines with a comment to send again (a reminder without comment would not tell the family what to correct).
     */
    protected static function withComment(Builder $query): Builder
    {
        return $query->whereNotNull('rejection_comment')->where('rejection_comment', '!=', '');
    }

    /**
     * Eager load of a request: family and date of the last change made by the family.
     */
    protected static function withRequestDetails(Builder|Relation $query): Builder|Relation
    {
        return $query->with('family')
            ->withMax('submissionLogs as last_family_edit_at', 'created_at')
            ->withCasts(['last_family_edit_at' => 'datetime']);
    }

    protected function rejectedRequests(): Collection
    {
        return self::withRequestDetails($this->rejectedRequestsQuery())
            ->with('children')
            ->orderBy('status_changed_at')
            ->get();
    }

    protected function rejectedChildren(): Collection
    {
        return $this->rejectedChildrenQuery()
            ->with(['giftRequest' => fn ($q) => self::withRequestDetails($q)])
            ->orderBy('status_changed_at')
            ->get();
    }

    /**
     * Select every line of a list, or clear the selection when all are already selected.
     */
    public function toggleAll(string $list): void
    {
        $property = $this->selectionProperty($list);

        if ($property === null) {
            return;
        }

        $allIds = match ($list) {
            self::LIST_ACCESS_LINKS => $this->unusedAccessLinks
                ->filter(fn (UnusedAccessLink $link) => $link->canBeReminded())
                ->pluck('email')->all(),
            self::LIST_NEW_SEASON => $this->familyIdsWaitingForInvitation()->all(),
            self::LIST_REQUESTS => self::withComment($this->rejectedRequestsQuery())->pluck('id')->map(fn ($id) => (string) $id)->all(),
            default => self::withComment($this->rejectedChildrenQuery())->pluck('id')->map(fn ($id) => (string) $id)->all(),
        };

        $this->{$property} = array_diff($allIds, $this->{$property}) === [] ? [] : $allIds;
    }

    protected function selectionProperty(string $list): ?string
    {
        return match ($list) {
            self::LIST_REQUESTS => 'selectedRequestIds',
            self::LIST_CHILDREN => 'selectedChildIds',
            self::LIST_ACCESS_LINKS => 'selectedEmails',
            self::LIST_NEW_SEASON => 'selectedFamilyIds',
            default => null,
        };
    }

    /**
     * Reason why no reminder can be sent (no active season, registrations blocked by an admin
     * or modification deadline passed: the family could not correct its request), or null.
     */
    #[Computed]
    public function sendBlockedMessage(): ?string
    {
        if ($this->activeSeason === null) {
            return null;
        }

        return app(SeasonService::class)->getRegistrationClosedMessage($this->activeSeason, hasRequest: true);
    }

    public function getCanSendProperty(): bool
    {
        return $this->activeSeason !== null && $this->sendBlockedMessage === null;
    }

    /**
     * Reason why families without a request cannot register (admin block, modification deadline
     * passed or gift limit reached): no access link reminder can be sent, or null.
     */
    #[Computed]
    public function accessLinkBlockedMessage(): ?string
    {
        if ($this->activeSeason === null) {
            return null;
        }

        return app(SeasonService::class)->getRegistrationClosedMessage($this->activeSeason);
    }

    public function getCanSendAccessLinksProperty(): bool
    {
        return $this->activeSeason !== null && $this->accessLinkBlockedMessage === null;
    }

    /**
     * Emails of the active season that requested an access link without registering a request
     * (computed once per request, shared by the actions and the render).
     *
     * @return SupportCollection<int, UnusedAccessLink>
     */
    #[Computed]
    public function unusedAccessLinks(): SupportCollection
    {
        return $this->activeSeason ? app(AccessLinkReminderService::class)->unusedLinks($this->activeSeason) : collect();
    }

    /**
     * Send a reminder with the access link (valid 4 days from now) to the selected emails still without a request.
     */
    public function sendAccessLinkReminders(): void
    {
        if (! $this->can_send_access_links) {
            return;
        }

        if ($this->selectedEmails === []) {
            session()->flash('error', 'Aucune ligne sélectionnée.');

            return;
        }

        try {
            $sent = app(AccessLinkReminderService::class)->send($this->activeSeason, $this->selectedEmails);
        } catch (LockTimeoutException) {
            session()->flash('error', 'Une autre relance est en cours d\'envoi, veuillez réessayer dans un instant.');

            return;
        }

        $this->selectedEmails = [];
        unset($this->unusedAccessLinks);

        if ($sent === 0) {
            session()->flash('error', 'Aucune relance envoyée : les adresses sélectionnées ont enregistré une demande, ouvert leur lien ou été relancées entre-temps.');

            return;
        }

        session()->flash('message', "Relance envoyée à {$sent} adresse(s), avec un lien valable ".EmailToken::VALIDITY_DAYS.' jours.');
    }

    /**
     * Send the correction request again (same comments, access link valid 4 days from now): one email per family,
     * gathering the family comment and the comments of its selected children.
     */
    public function sendReminders(): void
    {
        if (! $this->can_send) {
            return;
        }

        $requestIds = collect($this->selectedRequestIds)
            ->merge(Child::whereKey($this->selectedChildIds)->pluck('gift_request_id'))
            ->map(fn ($id) => (string) $id)
            ->unique();

        if ($requestIds->isEmpty()) {
            session()->flash('error', 'Aucune ligne sélectionnée.');

            return;
        }

        $sent = $requestIds->filter(fn (string $requestId) => $this->sendReminder($requestId))->count();

        $this->selectedRequestIds = [];
        $this->selectedChildIds = [];

        if ($sent === 0) {
            session()->flash('error', 'Aucun rappel envoyé : les lignes sélectionnées ont été corrigées entre-temps par les familles.');

            return;
        }

        session()->flash('message', "Rappel envoyé à {$sent} famille(s), avec un lien valable ".EmailToken::VALIDITY_DAYS.' jours.');
    }

    /**
     * Send the reminder of one family. The comment is built under a lock of its request (a request
     * or child corrected by the family in the meantime is no longer refused and is not reminded);
     * the new token and the email are created once the transaction is committed.
     */
    protected function sendReminder(string $requestId): bool
    {
        $reminder = DB::transaction(function () use ($requestId): ?array {
            $request = GiftRequest::where('season_id', $this->activeSeason->id)
                ->with('family')
                ->lockForUpdate()
                ->find($requestId);

            if ($request === null) {
                return null;
            }

            $comments = [];

            if (in_array($requestId, $this->selectedRequestIds, true)
                && $request->status === GiftRequest::STATUS_REJECTED
                && filled($request->rejection_comment)) {
                $comments[] = $request->rejection_comment;
            }

            $children = self::withComment($this->rejectedChildrenQuery())
                ->where('gift_request_id', $requestId)
                ->whereKey($this->selectedChildIds)
                ->orderBy('first_name')
                ->lockForUpdate()
                ->get();

            foreach ($children as $child) {
                $comments[] = self::childRejectionComment($child->first_name, $child->rejection_comment);
            }

            return $comments === [] ? null : [$request, self::combineRejectionComments($comments)];
        });

        if ($reminder === null) {
            return false;
        }

        [$request, $comment] = $reminder;
        $this->sendCorrectionEmail($request, $comment, SentMailLog::PURPOSE_CORRECTION_REMINDER);

        return true;
    }

    /**
     * Whether every selectable line (with a comment to send) of a list is selected.
     *
     * @param  array<int, string>  $selectedIds
     */
    protected static function allSelected(Collection $lines, array $selectedIds): bool
    {
        $selectableIds = $lines->filter(fn ($line) => filled($line->rejection_comment))->pluck('id');

        return $selectableIds->isNotEmpty() && $selectableIds->diff($selectedIds)->isEmpty();
    }

    public function render()
    {
        $currentTab = in_array($this->tab, self::TABS, true) ? $this->tab : self::LIST_REQUESTS;
        $familyCount = $this->familiesQuery()->count();

        $requests = $this->activeSeason ? $this->rejectedRequests() : new Collection;
        $children = $this->activeSeason ? $this->rejectedChildren() : new Collection;

        $accessLinks = $this->unusedAccessLinks;
        $selectedRequestCount = $requests->pluck('id')->intersect($this->selectedRequestIds)->count();
        $selectedChildCount = $children->pluck('id')->intersect($this->selectedChildIds)->count();
        $selectableEmails = $accessLinks->filter(fn (UnusedAccessLink $link) => $link->canBeReminded())->pluck('email');

        $newSeason = $this->newSeasonViewData();

        return view('livewire.admin.reminders', [
            ...$newSeason,
            'activeSeason' => $this->activeSeason,
            'tabs' => [
                self::LIST_REQUESTS => "Familles refusées ({$requests->count()})",
                self::LIST_CHILDREN => "Enfants refusés ({$children->count()})",
                self::LIST_ACCESS_LINKS => "Liens demandés non utilisés ({$accessLinks->count()})",
                self::LIST_NEW_SEASON => "Nouvelle saison ({$newSeason['invitableCount']})",
                self::LIST_FAMILIES => "Familles par saison ({$familyCount})",
            ],
            'currentTab' => $currentTab,
            'families' => $currentTab === self::LIST_FAMILIES ? $this->familiesQuery()->get() : null,
            'requests' => $requests,
            'children' => $children,
            'accessLinks' => $accessLinks,
            'allAccessLinksSelected' => $selectableEmails->isNotEmpty() && $selectableEmails->diff($this->selectedEmails)->isEmpty(),
            'selectedAccessLinkCount' => $selectableEmails->intersect($this->selectedEmails)->count(),
            'allRequestsSelected' => self::allSelected($requests, $this->selectedRequestIds),
            'allChildrenSelected' => self::allSelected($children, $this->selectedChildIds),
            // Only the selected lines still listed (a line corrected in the meantime is no longer sent),
            // per tab: the selection is shared by both correction tabs
            'selectedRequestCount' => $selectedRequestCount,
            'selectedChildCount' => $selectedChildCount,
            'selectedCount' => $selectedRequestCount + $selectedChildCount,
        ]);
    }
}
