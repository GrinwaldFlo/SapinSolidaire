<?php

namespace App\Console\Commands;

use App\Models\AdminActionLog;
use App\Services\ProofOfHabitationPurger;
use App\SystemTests\SystemTestPaths;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Scheduled every day (routes/console.php), also while the site is locked.
 */
class PurgeProofsOfHabitation extends Command
{
    protected $signature = 'proofs:purge {--dry-run : Liste les justificatifs concernés sans les supprimer}';

    protected $description = 'Supprime les justificatifs de domicile une semaine après la fin de leur saison';

    public function handle(ProofOfHabitationPurger $purger): int
    {
        // The browser tests move the real seasons to the past: their proofs would look expired
        if (is_file(SystemTestPaths::snapshot())) {
            $this->error('Tests système en cours (ou interrompus) : aucune suppression. Au besoin, lancer system-test:cleanup.');

            return Command::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->listFiles($purger);

            return Command::SUCCESS;
        }

        $result = $purger->purge();
        $deleted = $result['proofs'] + $result['unlinked'] + $result['uploads'];

        $summary = "{$result['proofs']} justificatif(s) de saisons terminées, "
            ."{$result['unlinked']} fichier(s) sans demande et "
            ."{$result['uploads']} envoi(s) abandonné(s) supprimé(s).";
        $this->info($summary);

        if ($deleted > 0) {
            AdminActionLog::record(AdminActionLog::ACTION_PROOFS_PURGED, 'Suppression automatique : '.$summary);
        }

        if ($result['failed'] !== []) {
            $this->error(count($result['failed']).' fichier(s) non supprimé(s), voir le journal Laravel.');
            Log::error('Proofs of habitation not deleted', ['paths' => $result['failed']]);

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function listFiles(ProofOfHabitationPurger $purger): void
    {
        $requests = $purger->expiredRequests()->with('season')->get();

        if ($requests->isNotEmpty()) {
            $this->table(
                ['Saison', 'Fin', 'Justificatifs'],
                $requests->groupBy('season_id')->map(fn ($group) => [
                    $group->first()->season->name,
                    $group->first()->season->end_date->format('d.m.Y'),
                    $group->count(),
                ])->values()->all()
            );
        }

        $this->line('Justificatifs de saisons terminées : '.$requests->count());
        $this->line('Fichiers sans demande : '.$purger->unlinkedFiles()->count());
        $this->line('Envois abandonnés : '.$purger->abandonedUploads()->count());
        $this->info('Aucune suppression (--dry-run).');
    }
}
