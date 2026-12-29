<?php

namespace App\Services;

use App\Mail\NewSeasonInvitationMail;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\RegistrationFunnelCounter;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Families of the previous season and the invitation sent to them, once the new season is open,
 * to ask for a gift again (access link valid 4 days from the sending).
 */
class NewSeasonInvitationService
{
    /**
     * Seconds a send waits for another send of the same season to finish.
     */
    private const SEND_LOCK_WAIT_SECONDS = 10;

    /**
     * Every family with a request (any status) in the season before the given one, by name,
     * with the reason why it cannot be invited, if any.
     *
     * @return Collection<int, NewSeasonInvitation>
     */
    public function invitations(Season $season): Collection
    {
        $previousSeason = $season->previousWithRequests();

        if ($previousSeason === null) {
            return collect();
        }

        $families = Family::withRequestInEverySeason([$previousSeason->id])
            // Preloaded for the consecutive years limit (one query instead of one per family)
            ->with('giftRequests.season')
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();
        $children = Child::whereHas('giftRequest', fn (Builder $query) => $query->where('season_id', $previousSeason->id))
            ->with('giftRequest:id,family_id')
            ->orderByDesc('birth_year')
            ->orderBy('first_name')
            ->get()
            ->groupBy(fn (Child $child) => $child->giftRequest->family_id);
        $lastInvitations = SentMailLog::sentSinceByEmail(SentMailLog::PURPOSE_NEW_SEASON_INVITATION, $season->start_date)
            ->selectRaw('MAX(created_at) as last_invited_at')
            ->pluck('last_invited_at', 'email_key');
        $maxConsecutiveYears = Setting::getMaxConsecutiveYears();
        $maxChildAge = Setting::getMaxChildAge();

        return $families->map(function (Family $family) use ($season, $children, $lastInvitations, $maxConsecutiveYears, $maxChildAge) {
            $familyChildren = $children->get($family->id, collect());
            $lastInvitedAt = $lastInvitations->get(UnusedAccessLink::key($family->email));

            return new NewSeasonInvitation(
                family: $family,
                children: $familyChildren,
                ineligibleReason: $this->ineligibleReason($family, $familyChildren, $season, $maxConsecutiveYears, $maxChildAge),
                lastInvitedAt: $lastInvitedAt ? Carbon::parse($lastInvitedAt) : null,
            );
        })->toBase();
    }

    /**
     * Send the invitation to the selected families that can still be invited: the list is computed
     * again, the selection only filters it. Returns the number sent.
     *
     * @param  array<int, string>  $familyIds
     */
    public function send(Season $season, array $familyIds): int
    {
        // One send at a time: the second one sees the invitations of the first (recently invited families are skipped)
        return Cache::lock("new-season-invitations:{$season->id}", 300)
            ->block(self::SEND_LOCK_WAIT_SECONDS, fn (): int => $this->sendSelected($season, $familyIds));
    }

    /**
     * @param  array<int, string>  $familyIds
     */
    private function sendSelected(Season $season, array $familyIds): int
    {
        $mailer = app(FamilyMailer::class);
        $funnel = app(RegistrationFunnel::class);

        return $this->invitations($season)
            ->filter(fn (NewSeasonInvitation $invitation) => $invitation->canBeInvited()
                && in_array($invitation->family->id, $familyIds, true))
            ->each(function (NewSeasonInvitation $invitation) use ($season, $mailer, $funnel): void {
                $family = $invitation->family;
                $token = EmailToken::createForEmail($family->email);
                // Like a link requested on the home page: counted once per registration
                $funnel->record($season, $family->email, RegistrationFunnelCounter::STEP_LINK_REQUESTED);
                $mailer->queueForEmail(
                    $family->email,
                    new NewSeasonInvitationMail($family->email, $token->token, (string) $family->last_name, $season->name),
                    SentMailLog::PURPOSE_NEW_SEASON_INVITATION,
                    $family,
                );
            })
            ->count();
    }

    /**
     * Why the family cannot receive a gift this season (same rules as the family form), or null.
     *
     * @param  Collection<int, Child>  $children
     */
    private function ineligibleReason(
        Family $family,
        Collection $children,
        Season $season,
        int $maxConsecutiveYears,
        int $maxChildAge,
    ): ?string {
        return match (true) {
            $family->giftRequests->contains('season_id', $season->id) => 'Déjà inscrite cette saison',
            $family->isExcluded() => 'Famille exclue',
            $family->hasReachedConsecutiveYearsLimit($season, $maxConsecutiveYears) => "Limite d'années consécutives atteinte",
            ! $children->contains(fn (Child $child) => $child->isWithinMaxAge($maxChildAge)) => "Aucun enfant de {$maxChildAge} ans ou moins",
            default => null,
        };
    }
}
