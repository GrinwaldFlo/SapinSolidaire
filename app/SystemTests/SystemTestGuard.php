<?php

namespace App\SystemTests;

use RuntimeException;

/**
 * The system tests write to the database they run on: they are refused outside APP_ENV=local.
 */
final class SystemTestGuard
{
    public static function ensureAllowed(): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException(
                'Les tests système ne peuvent être lancés qu\'avec APP_ENV=local (environnement actuel : '.app()->environment().').'
            );
        }
    }

    /**
     * The tests must never send a real email: "file" mailer, no IMAP copy, dedicated queue.
     * Checked before every test (a wrong configuration stops the run before anything is sent).
     */
    public static function ensureSafeMailing(): void
    {
        $problems = array_filter([
            config('mail.default') !== 'file' ? 'mailer « '.config('mail.default').' » au lieu de « file »' : null,
            config('mail.imap_copy.enabled') ? 'copie IMAP activée' : null,
            config('queue.default') !== 'database' || config('queue.connections.database.queue') !== config('system_tests.queue')
                ? 'file d\'attente « '.config('queue.default').' / '.config('queue.connections.database.queue').' » au lieu de « database / '.config('system_tests.queue').' »'
                : null,
        ]);

        if ($problems !== []) {
            throw new RuntimeException('Configuration dangereuse pour les tests système (des e-mails seraient réellement envoyés) : '.implode(', ', $problems).'. Lancez les tests avec "php artisan system-test:run".');
        }
    }

    /**
     * The tests need the database prepared by system-test:prepare (snapshot taken, test admin created).
     */
    public static function ensurePrepared(): void
    {
        self::ensureAllowed();

        if (! is_file(SystemTestPaths::snapshot())) {
            throw new RuntimeException(
                'Base de données non préparée pour les tests système : lancez "php artisan system-test:run".'
            );
        }
    }
}
