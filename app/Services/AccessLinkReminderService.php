<?php

namespace App\Services;

use App\Mail\AccessLinkReminderMail;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\RegistrationFunnelCounter;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Emails that requested an access link during the season without registering a request,
 * and the reminder sent to them with a new 48h link.
 *
 * Whether the link was opened is only known while its token exists (48h, then deleted daily
 * with the funnel steps it recorded): the list therefore holds every email without a request.
 */
class AccessLinkReminderService
{
    /**
     * Emails to remind, oldest link request first. Families excluded or at the consecutive
     * years limit are left out: they could not register.
     *
     * @return Collection<int, UnusedAccessLink>
     */
    public function unusedLinks(Season $season): Collection
    {
        $requests = $this->sentMailsQuery($season, SentMailLog::PURPOSE_ACCESS_LINK)
            ->selectRaw('MAX(recipient_email) as email, COUNT(*) as request_count, MAX(created_at) as last_requested_at')
            ->get();

        if ($requests->isEmpty()) {
            return collect();
        }

        $keys = $requests->pluck('email_key')->all();
        $families = $this->families($season, $keys);
        $reminders = $this->sentMailsQuery($season, SentMailLog::PURPOSE_ACCESS_LINK_REMINDER, $keys)
            ->selectRaw('MAX(created_at) as last_reminder_at')
            ->pluck('last_reminder_at', 'email_key');
        $tokens = EmailToken::whereIn(DB::raw('LOWER(email)'), $keys)->get()
            ->keyBy(fn (EmailToken $token) => UnusedAccessLink::key($token->email));
        $maxConsecutiveYears = Setting::getMaxConsecutiveYears();

        return $requests
            ->reject(function ($request) use ($families, $season, $maxConsecutiveYears): bool {
                $family = $families->get($request->email_key);

                return $family !== null && ($family->has_season_request
                    || $family->isExcluded()
                    || $family->hasReachedConsecutiveYearsLimit($season, $maxConsecutiveYears));
            })
            ->map(fn ($request) => new UnusedAccessLink(
                email: $request->email,
                family: $families->get($request->email_key),
                requestCount: (int) $request->request_count,
                lastRequestedAt: Carbon::parse($request->last_requested_at),
                lastReminderAt: ($reminderAt = $reminders->get($request->email_key)) ? Carbon::parse($reminderAt) : null,
                linkStatus: $this->linkStatus($tokens->get($request->email_key)),
            ))
            ->sortBy(fn (UnusedAccessLink $link) => $link->lastRequestedAt)
            ->values();
    }

    /**
     * Send the reminder (new 48h link) to the selected emails that can still be reminded:
     * the list is computed again, the selection only filters it. Returns the number sent.
     *
     * @param  array<int, string>  $emails
     */
    public function send(Season $season, array $emails): int
    {
        $selectedKeys = array_map(UnusedAccessLink::key(...), $emails);
        $mailer = app(FamilyMailer::class);
        $sent = 0;

        foreach ($this->unusedLinks($season) as $link) {
            if (! $link->canBeReminded() || ! in_array(UnusedAccessLink::key($link->email), $selectedKeys, true)) {
                continue;
            }

            $token = EmailToken::createForEmail($link->email);
            $mailer->queueForEmail(
                $link->email,
                new AccessLinkReminderMail($link->email, $token->token),
                SentMailLog::PURPOSE_ACCESS_LINK_REMINDER,
                $link->family,
            );
            $sent++;
        }

        return $sent;
    }

    /**
     * Mails of a purpose sent since the season start, grouped by email (case-insensitive).
     *
     * @param  array<int, string>|null  $keys
     */
    private function sentMailsQuery(Season $season, string $purpose, ?array $keys = null)
    {
        return SentMailLog::query()
            ->selectRaw('LOWER(recipient_email) as email_key')
            ->where('purpose', $purpose)
            ->where('created_at', '>=', $season->start_date->copy()->startOfDay())
            ->when($keys !== null, fn ($query) => $query->whereIn(DB::raw('LOWER(recipient_email)'), $keys))
            ->groupByRaw('LOWER(recipient_email)');
    }

    /**
     * Families of the given emails, keyed by email, with whether they have a request this season.
     *
     * @param  array<int, string>  $keys
     * @return Collection<string, Family>
     */
    private function families(Season $season, array $keys): Collection
    {
        return Family::whereIn(DB::raw('LOWER(email)'), $keys)
            ->withExists(['giftRequests as has_season_request' => fn ($query) => $query->where('season_id', $season->id)])
            ->get()
            ->keyBy(fn (Family $family) => UnusedAccessLink::key($family->email));
    }

    private function linkStatus(?EmailToken $token): string
    {
        if ($token === null) {
            return UnusedAccessLink::LINK_UNKNOWN;
        }

        return in_array(RegistrationFunnelCounter::STEP_LINK_OPENED, $token->funnel_steps ?? [], true)
            ? UnusedAccessLink::LINK_OPENED
            : UnusedAccessLink::LINK_NOT_OPENED;
    }
}
