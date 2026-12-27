<?php

namespace App\Livewire\Admin;

use App\Services\Statistics\SeasonStatistics;
use Livewire\Component;

class Statistics extends Component
{
    /** Season of the registrations by date, the latest one by default */
    public ?string $registrationSeasonId = null;

    public function render(SeasonStatistics $statistics)
    {
        $report = $statistics->report();
        $seasons = collect($report['seasons']);

        // Only a season of the page, whatever the browser sends
        $season = $seasons->firstWhere('id', $this->registrationSeasonId) ?? $seasons->last();
        $this->registrationSeasonId = $season['id'] ?? null;

        return view('livewire.admin.statistics', [
            ...$report,
            'registrationSeason' => $season,
            'registrations' => $season ? $statistics->registrationsByDay($season['id']) : null,
        ]);
    }
}
