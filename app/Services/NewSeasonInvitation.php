<?php

namespace App\Services;

use App\Models\Child;
use App\Models\Family;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * A family of the previous season, with whether it can be invited to ask for a gift in the new one.
 */
final readonly class NewSeasonInvitation
{
    /**
     * Minutes during which a family just invited cannot be invited again (e.g. by another admin).
     */
    public const RECENT_INVITATION_MINUTES = UnusedAccessLink::RECENT_REMINDER_MINUTES;

    /**
     * @param  Collection<int, Child>  $children  Children of the request of the previous season
     * @param  string|null  $ineligibleReason  Why the family cannot receive a gift this season, or null
     */
    public function __construct(
        public Family $family,
        public Collection $children,
        public ?string $ineligibleReason,
        public ?Carbon $lastInvitedAt,
    ) {}

    /**
     * Why the family cannot be invited now, or null.
     */
    public function blockedReason(): ?string
    {
        if ($this->ineligibleReason !== null) {
            return $this->ineligibleReason;
        }

        return $this->lastInvitedAt?->gt(now()->subMinutes(self::RECENT_INVITATION_MINUTES))
            ? 'Invitation envoyée il y a moins de '.self::RECENT_INVITATION_MINUTES.' minutes'
            : null;
    }

    public function canBeInvited(): bool
    {
        return $this->blockedReason() === null;
    }

    /**
     * Families taken by "Tout cocher": those already invited this season can only be checked one by one.
     */
    public function isWaitingForInvitation(): bool
    {
        return $this->canBeInvited() && $this->lastInvitedAt === null;
    }
}
