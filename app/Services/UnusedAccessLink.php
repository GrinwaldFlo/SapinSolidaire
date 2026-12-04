<?php

namespace App\Services;

use App\Models\Family;
use Illuminate\Support\Carbon;

/**
 * An email that requested an access link this season without registering a request.
 */
final readonly class UnusedAccessLink
{
    /**
     * The link of the current token was opened (the family is filling the form).
     */
    public const LINK_OPENED = 'opened';

    /**
     * The current token was not opened yet.
     */
    public const LINK_NOT_OPENED = 'not_opened';

    /**
     * No token left (expired tokens are deleted daily with the steps they recorded): unknown.
     */
    public const LINK_UNKNOWN = 'unknown';

    /**
     * Minutes during which an email just reminded cannot be reminded again (a second send,
     * e.g. by another admin, would replace the token of the email just sent).
     */
    public const RECENT_REMINDER_MINUTES = 10;

    public const LINK_LABELS = [
        self::LINK_OPENED => 'Oui',
        self::LINK_NOT_OPENED => 'Non',
        self::LINK_UNKNOWN => 'Inconnu',
    ];

    public function __construct(
        public string $email,
        public ?Family $family,
        public int $requestCount,
        public Carbon $lastRequestedAt,
        public ?Carbon $lastReminderAt,
        public string $linkStatus,
    ) {}

    /**
     * Key used to compare emails (the family may type its address with another case).
     */
    public static function key(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function canBeReminded(): bool
    {
        return $this->reminderBlockedReason() === null;
    }

    /**
     * Why the email cannot be reminded now, or null. A family that opened its current link is
     * filling the form: a reminder would replace the token of the open form.
     */
    public function reminderBlockedReason(): ?string
    {
        if ($this->linkStatus === self::LINK_OPENED) {
            return 'Lien ouvert : la famille remplit le formulaire';
        }

        if ($this->lastReminderAt?->gt(now()->subMinutes(self::RECENT_REMINDER_MINUTES))) {
            return 'Relance envoyée il y a moins de '.self::RECENT_REMINDER_MINUTES.' minutes';
        }

        return null;
    }

    public function linkStatusLabel(): string
    {
        return self::LINK_LABELS[$this->linkStatus];
    }
}
