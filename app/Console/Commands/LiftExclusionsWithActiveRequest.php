<?php

namespace App\Console\Commands;

use App\Models\AdminActionLog;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Lifts the exclusion of families excluded while their active-season request is not finally rejected
 * (exclusion carried over by a duplicate merge before the merge let the admin choose it).
 * Their request and children are left as they are.
 */
class LiftExclusionsWithActiveRequest extends Command
{
    protected $signature = 'families:lift-exclusions-with-active-request {--dry-run : Liste les familles concernées sans les modifier}';

    protected $description = "Lève l'exclusion des familles exclues dont la demande de la saison active n'est pas refusée définitivement";

    public function handle(): int
    {
        $season = Season::getActive();

        if (! $season) {
            $this->warn('Aucune saison active.');

            return Command::SUCCESS;
        }

        $families = $this->query($season)
            ->with(['giftRequests' => fn ($q) => $q->where('season_id', $season->id)])
            ->orderBy('last_name')
            ->get();

        if ($families->isEmpty()) {
            $this->info('Aucune famille exclue avec une demande active.');

            return Command::SUCCESS;
        }

        $this->table(
            ['Famille', 'Exclue le', 'Motif', 'Demande (statut / n°)'],
            $families->map(fn (Family $family) => [
                $family->full_name,
                $family->excluded_at?->format('d.m.Y H:i'),
                str($family->exclusion_reason ?? '—')->limit(60)->toString(),
                $family->giftRequests->map(fn (GiftRequest $r) => $r->status_label.' / '.($r->family_number ?? '—'))->implode(', '),
            ])->all()
        );

        if ($this->option('dry-run')) {
            $this->info($families->count().' famille(s) à corriger (aucune modification, --dry-run).');

            return Command::SUCCESS;
        }

        $lifted = 0;

        foreach ($families as $family) {
            $locked = DB::transaction(function () use ($family, $season) {
                $locked = $this->query($season)->whereKey($family->id)->lockForUpdate()->first();
                $locked?->clearExclusion();

                return $locked;
            });

            if ($locked) {
                AdminActionLog::record(
                    AdminActionLog::ACTION_FAMILY_STATUS_RESET,
                    'Exclusion levée (demande de la saison active non refusée): '.$family->full_name
                        .' — Ancien motif: '.($family->exclusion_reason ?? '—'),
                    $family->id,
                    $family->giftRequests->first()?->id
                );
                $lifted++;
            }
        }

        $this->info("{$lifted} famille(s) corrigée(s).");

        return Command::SUCCESS;
    }

    /**
     * Excluded families whose active-season request is not finally rejected.
     */
    private function query(Season $season): Builder
    {
        return Family::whereNotNull('excluded_at')
            ->whereHas('giftRequests', fn (Builder $q) => $q
                ->where('season_id', $season->id)
                ->where('status', '!=', GiftRequest::STATUS_REJECTED_FINAL));
    }
}
