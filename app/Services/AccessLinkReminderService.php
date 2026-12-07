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
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Emails that requested an access link during the season without registering a request,
 * and the reminder sent to them with the access link (valid 4 days from now).
 *
 * Whether the link was opened is only known while its token exists (4 days after the last request, then deleted daily
 * with the funnel steps it recorded): the list therefore holds every email without a request.
 */
class AccessLinkReminderService
{
    /**
     * Seconds a send waits for another send of the same season to finish.
     */
    private const SEND_LOCK_WAIT_SECONDS = 10;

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
        // Expired tokens (not deleted yet) no longer tell anything; the latest token wins
        $tokens = EmailToken::whereIn(DB::raw('LOWER(email)'), $keys)
            ->where('expires_at', '>', now())
            ->orderBy('created_at')
            ->get()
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
                // A known family is reached at its stored address (the form finds it by exact email)
                email: $families->get($request->email_key)?->email ?? $request->email,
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
     * Send the reminder (access link valid 4 days from now) to the selected emails that can still be reminded:
     * the list is computed again, the selection only filters it. Returns the number sent.
     *
     * @param  array<int, string>  $emails
     */
    public function send(Season $season, array $emails): int
    {
        // Two admins sending at the same time would remind the same emails twice: one send at a time,
        // the second one sees the reminders of the first (recently reminded emails are skipped)
        return Cache::lock("access-link-reminders:{$season->id}", 60)
            ->block(self::SEND_LOCK_WAIT_SECONDS, fn (): int => $this->sendSelected($season, $emails));
    }

    /**
     * @param  array<int, string>  $emails
     */
    private function sendSelected(Season $season, array $emails): int
    {
        $selectedKeys = array_map(UnusedAccessLink::key(...), $emails);
        $mailer = app(FamilyMailer::class);
        $funnel = app(RegistrationFunnel::class);
        $sent = 0;

        foreach ($this->unusedLinks($season) as $link) {
            if (! $link->canBeReminded() || ! in_array(UnusedAccessLink::key($link->email), $selectedKeys, true)) {
                continue;
            }

            $token = EmailToken::createForEmail($link->email);
            // Like a link requested on the home page: counted once per registration (a new one when the previous link expired)
            $funnel->record($season, $link->email, RegistrationFunnelCounter::STEP_LINK_REQUESTED);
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
            // Preloaded for the consecutive years limit (one query instead of one per family)
            ->with('giftRequests.season')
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
