<?php

namespace App\Console\Commands;

use App\Models\AdminActionLog;
use App\Models\GiftRequest;
use App\Models\Season;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Applies the final rejection rule to requests of the active season finally rejected before it existed
 * (printed gift cards were kept): every child becomes finally rejected and the numbers, codes and
 * pickup slot are freed (GiftRequest::releaseFinalRejection()).
 */
class ReleaseFinalRejections extends Command
{
    protected $signature = 'gift-requests:release-final-rejections {--dry-run : Liste les demandes concernées sans les modifier}';

    protected $description = 'Refuse les enfants des familles refusées définitivement (saison active) et libère leurs numéros';

    public function handle(): int
    {
        $season = Season::getActive();

        if (! $season) {
            $this->warn('Aucune saison active.');

            return Command::SUCCESS;
        }

        $requests = GiftRequest::with(['family', 'children'])
            ->where('season_id', $season->id)
            ->finallyRejectedToRelease()
            ->get();

        if ($requests->isEmpty()) {
            $this->info('Aucune demande refusée définitivement à corriger.');

            return Command::SUCCESS;
        }

        $this->table(
            ['Famille', 'N° famille', 'Enfants (statut / code)'],
            $requests->map(fn (GiftRequest $request) => [
                $request->family?->full_name ?? '—',
                $request->family_number ?? '—',
                $request->children
                    ->map(fn ($child) => $child->first_name.' ('.$child->status_label.($child->code ? ' / '.$child->code : '').')')
                    ->implode(', '),
            ])->all()
        );

        if ($this->option('dry-run')) {
            $this->info($requests->count().' demande(s) à corriger (aucune modification, --dry-run).');

            return Command::SUCCESS;
        }

        $released = 0;

        foreach ($requests as $request) {
            $done = DB::transaction(function () use ($request) {
                // Season first, as the label printing
                Season::lockForNumbering($request->season_id);
                $locked = GiftRequest::whereKey($request->id)
                    ->finallyRejectedToRelease()
                    ->lockForUpdate()
                    ->first();

                $locked?->releaseFinalRejection();

                return $locked !== null;
            });

            if ($done) {
                AdminActionLog::record(
                    AdminActionLog::ACTION_FINAL_REJECTION_RELEASED,
                    'Enfants refusés et numéros libérés (famille refusée définitivement): '
                        .($request->family?->full_name ?? '—')
                        .($request->family_number ? ' — ancien n° '.$request->family_number : ''),
                    $request->family_id,
                    $request->id
                );
                $released++;
            }
        }

        $this->info("{$released} demande(s) corrigée(s).");

        return Command::SUCCESS;
    }
}
