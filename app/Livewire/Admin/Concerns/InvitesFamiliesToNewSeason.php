<?php

namespace App\Livewire\Admin\Concerns;

use App\Models\EmailToken;
use App\Services\NewSeasonInvitation;
use App\Services\NewSeasonInvitationService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;

/**
 * "Nouvelle saison" tab of the Reminders page: invites the families of the previous season to ask
 * for a gift in the active one. Sending follows the same block as the access link reminders
 * (can_send_access_links): the invited families have no request yet.
 */
trait InvitesFamiliesToNewSeason
{
    /**
     * Sent by the browser: only used to filter the server-side list.
     *
     * @var array<int, string>
     */
    public array $selectedFamilyIds = [];

    /**
     * @return Collection<int, NewSeasonInvitation>
     */
    #[Computed]
    public function newSeasonInvitations(): Collection
    {
        return $this->activeSeason ? app(NewSeasonInvitationService::class)->invitations($this->activeSeason) : collect();
    }

    /**
     * Families taken by "Tout cocher" (already invited ones left out, to avoid sending twice by mistake).
     *
     * @return Collection<int, string>
     */
    protected function familyIdsWaitingForInvitation(): Collection
    {
        return $this->newSeasonInvitations
            ->filter(fn (NewSeasonInvitation $invitation) => $invitation->isWaitingForInvitation())
            ->map(fn (NewSeasonInvitation $invitation) => $invitation->family->id)
            ->values();
    }

    public function sendNewSeasonInvitations(): void
    {
        if (! $this->can_send_access_links) {
            return;
        }

        if ($this->selectedFamilyIds === []) {
            session()->flash('error', 'Aucune ligne sélectionnée.');

            return;
        }

        try {
            $sent = app(NewSeasonInvitationService::class)->send($this->activeSeason, $this->selectedFamilyIds);
        } catch (LockTimeoutException) {
            session()->flash('error', 'Un autre envoi d\'invitations est en cours, veuillez réessayer dans un instant.');

            return;
        }

        $this->selectedFamilyIds = [];
        unset($this->newSeasonInvitations);

        if ($sent === 0) {
            session()->flash('error', 'Aucune invitation envoyée : les familles sélectionnées se sont inscrites, ont été invitées ou ne peuvent plus recevoir de cadeau entre-temps.');

            return;
        }

        session()->flash('message', "Invitation envoyée à {$sent} famille(s), avec un lien valable ".EmailToken::VALIDITY_DAYS.' jours.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function newSeasonViewData(): array
    {
        $invitableIds = $this->newSeasonInvitations
            ->filter(fn (NewSeasonInvitation $invitation) => $invitation->canBeInvited())
            ->map(fn (NewSeasonInvitation $invitation) => $invitation->family->id);
        $waitingIds = $this->familyIdsWaitingForInvitation();

        return [
            'invitations' => $this->newSeasonInvitations,
            'invitableCount' => $invitableIds->count(),
            'waitingInvitationCount' => $waitingIds->count(),
            'allInvitationsSelected' => $waitingIds->isNotEmpty() && $waitingIds->diff($this->selectedFamilyIds)->isEmpty(),
            'selectedInvitationCount' => $invitableIds->intersect($this->selectedFamilyIds)->count(),
        ];
    }
}
