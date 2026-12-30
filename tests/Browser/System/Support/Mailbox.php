<?php

namespace Tests\Browser\System\Support;

use App\SystemTests\SystemTestPaths;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\ExpectationFailedException;

/**
 * Emails of the run: the queued mails are sent by a worker on the test queue,
 * then read from the folder of the "file" mailer.
 */
final class Mailbox
{
    /**
     * Send the queued emails (dedicated test queue).
     */
    public static function deliver(): void
    {
        Artisan::call('queue:work', [
            'connection' => 'database',
            '--queue' => config('system_tests.queue'),
            '--stop-when-empty' => true,
            // Default: 3 seconds asleep on the empty queue before stopping
            '--sleep' => 0,
            '--tries' => 1,
        ]);
    }

    /**
     * @return Collection<int, SentMail>
     */
    public static function all(): Collection
    {
        self::deliver();

        return collect(glob(SystemTestPaths::mails().'/*.json') ?: [])
            ->sort()
            ->map(fn (string $file): SentMail => SentMail::fromFile($file))
            ->values();
    }

    /**
     * @return Collection<int, SentMail>
     */
    public static function for(string $email): Collection
    {
        return self::all()->filter(fn (SentMail $mail): bool => $mail->isFor($email))->values();
    }

    /**
     * Latest email received by the address, optionally whose subject contains the given text.
     */
    public static function latestFor(string $email, ?string $subjectContains = null): SentMail
    {
        $mail = self::for($email)
            ->filter(fn (SentMail $mail): bool => $subjectContains === null || str_contains($mail->subject, $subjectContains))
            ->last();

        if ($mail === null) {
            throw new ExpectationFailedException(
                "Aucun e-mail reçu par {$email}".($subjectContains !== null ? " avec l'objet contenant « {$subjectContains} »" : '').'.'
            );
        }

        return $mail;
    }

    public static function countFor(string $email): int
    {
        return self::for($email)->count();
    }
}
