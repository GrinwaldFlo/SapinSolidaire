<?php

namespace Tests\Browser\System\Support;

use App\Models\EmailToken;
use App\Models\Season;
use App\Models\SentMailLog;

/**
 * Simulates time passing by moving the season dates (and aging tokens or logs) in the database.
 * Every move is noted on the current scenario step of the report.
 */
final class TimeMachine
{
    /**
     * Modification deadline passed (yesterday): registrations and changes are closed.
     */
    public static function closeRegistrations(Season $season): void
    {
        $season->update(['modification_deadline' => now()->subDay()->toDateString()]);
        self::note("date limite de modification déplacée au {$season->modification_deadline->format('d.m.Y')} (passée)");
    }

    public static function reopenRegistrations(Season $season, int $days = 10): void
    {
        $season->update(['modification_deadline' => now()->addDays($days)->toDateString()]);
        self::note("date limite de modification déplacée au {$season->modification_deadline->format('d.m.Y')}");
    }

    /**
     * Season not open yet: it starts in $days days.
     */
    public static function startInFuture(Season $season, int $days = 5): void
    {
        $season->update([
            'start_date' => now()->addDays($days)->toDateString(),
            'end_date' => now()->addDays($days + 30)->toDateString(),
            'modification_deadline' => now()->addDays($days + 10)->toDateString(),
        ]);
        self::note("saison déplacée pour commencer le {$season->start_date->format('d.m.Y')}");
    }

    /**
     * Season over: it ended yesterday.
     */
    public static function endSeason(Season $season): void
    {
        $season->update([
            'start_date' => now()->subDays(40)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
            'modification_deadline' => now()->subDays(20)->toDateString(),
        ]);
        self::note("saison déplacée pour se terminer le {$season->end_date->format('d.m.Y')} (passée)");
    }

    /**
     * Access links of the email expired (more than 4 days after the last request).
     */
    public static function expireAccessLinks(string $email): void
    {
        EmailToken::where('email', $email)->update(['expires_at' => now()->subMinute()]);
        self::note("lien d'accès de {$email} expiré (plus de 4 jours)");
    }

    /**
     * Emails sent to the address are $minutes older.
     */
    public static function ageSentMails(string $email, int $minutes): void
    {
        SentMailLog::where('recipient_email', $email)->get()->each(function (SentMailLog $log) use ($minutes): void {
            $log->timestamps = false;
            $log->created_at = $log->created_at->subMinutes($minutes);
            $log->save();
        });
        self::note("e-mails envoyés à {$email} vieillis de {$minutes} minutes");
    }

    private static function note(string $text): void
    {
        Scenario::current()?->note('Simulation du temps : '.$text.'.');
    }
}
