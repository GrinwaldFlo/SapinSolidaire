<?php

namespace App\Livewire\Admin;

use App\Models\Family;
use App\Models\SentMailLog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class SentMailsLog extends Component
{
    use WithPagination;

    public string $emailSearch = '';

    public string $familySearch = '';

    public function updatedEmailSearch(): void
    {
        $this->resetPage();
    }

    public function updatedFamilySearch(): void
    {
        $this->resetPage();
    }

    public function render()
    {
        $query = SentMailLog::query()->with('sender');

        $emailSearch = trim($this->emailSearch);
        if ($emailSearch !== '') {
            $query->where('recipient_email', 'like', '%'.$emailSearch.'%');
        }

        $familySearch = trim($this->familySearch);
        if ($familySearch !== '') {
            $this->filterByFamilyName($query, $familySearch);
        }

        return view('livewire.admin.sent-mails-log', [
            'mailLogs' => $query
                ->latest()
                ->paginate(100),
        ]);
    }

    /**
     * Mail logs carry no family link: keep the mails sent to the email of a
     * family whose last or first name matches every word of the search.
     *
     * @param  Builder<SentMailLog>  $query
     */
    private function filterByFamilyName(Builder $query, string $search): void
    {
        $families = Family::query()->select(DB::raw('LOWER(email)'));

        foreach (preg_split('/\s+/', $search) as $word) {
            $like = '%'.$word.'%';
            $families->where(function (Builder $nameQuery) use ($like) {
                $nameQuery->where('last_name', 'like', $like)
                    ->orWhere('first_name', 'like', $like);
            });
        }

        $query->whereIn(DB::raw('LOWER(recipient_email)'), $families);
    }
}
