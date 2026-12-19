<?php

namespace App\Livewire\Admin;

use App\Livewire\Admin\Concerns\ShowsFamilyModal;
use App\Mail\GiftReceivedMail;
use App\Models\Child;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Services\FamilyMailer;
use App\Services\SlotAssignmentService;
use Illuminate\Support\Carbon;
use Livewire\Component;

class SendConfirmations extends Component
{
    use ShowsFamilyModal;

    /**
     * Auto-refresh interval of the page (reception day: follow the pickups live).
     */
    public const REFRESH_SECONDS = 30;

    public ?Season $activeSeason = null;

    public int $familyCount = 0;

    public bool $sending = false;

    public bool $hasEnoughSlots = true;

    public int $totalCapacity = 0;

    public int $familiesNeeded = 0;

    public bool $confirmationsSent = false;

    public ?string $previewHtml = null;

    public bool $showPreview = false;

    public function mount(): void
    {
        $this->activeSeason = Season::getActive();
        $this->autoAssignSlots();
        $this->loadData();
    }

    protected function loadData(): void
    {
        if (! $this->activeSeason) {
            return;
        }

        $service = app(SlotAssignmentService::class);
        $summary = $service->getSummary($this->activeSeason);

        $this->familyCount = $this->getPickupFamiliesQuery()->count();
        $this->totalCapacity = $summary['total_capacity'];
        $this->familiesNeeded = $summary['families_needed'];
        $this->hasEnoughSlots = $summary['has_enough'];
        $this->confirmationsSent = $this->activeSeason->hasSentConfirmationEmails();
    }

    /**
     * Polled by the page: reload the counters, render() reloads the list.
     */
    public function refreshList(): void
    {
        $this->loadData();
    }

    protected function autoAssignSlots(): void
    {
        if (! $this->activeSeason) {
            return;
        }

        $service = app(SlotAssignmentService::class);
        $service->assignUnassigned($this->activeSeason);
    }

    public function recalculateSlots(): void
    {
        if (! $this->activeSeason) {
            return;
        }

        // The families already know their slot: never move them (checked again, the page may be stale)
        if ($this->activeSeason->hasSentConfirmationEmails()) {
            $this->loadData();
            session()->flash('error', 'Les créneaux ne peuvent plus être recalculés : des e-mails de confirmation ont déjà été envoyés.');

            return;
        }

        $service = app(SlotAssignmentService::class);
        $count = $service->recalculateAll($this->activeSeason);

        $this->loadData();
        session()->flash('message', "Créneaux recalculés : {$count} famille(s) assignée(s).");
    }

    public function sendEmails(): void
    {
        if (! $this->activeSeason || $this->familyCount === 0) {
            return;
        }

        $this->sending = true;

        $requests = $this->getPickupFamiliesQuery()
            ->with(['family', 'children' => fn ($q) => $this->whereGiftToPickUp($q)])
            ->get();

        $mailer = app(FamilyMailer::class);
        $sent = 0;
        foreach ($requests as $request) {
            $mailer->queueForRequest(
                $request,
                new GiftReceivedMail($request, $this->activeSeason),
                SentMailLog::PURPOSE_GIFT_CONFIRMATION
            );

            // Update confirmation timestamp on all children whose gift is to pick up (printed or received)
            $this->whereGiftToPickUp($request->children())
                ->update(['confirmation_email_sent_at' => now()]);

            $sent++;
        }

        $this->sending = false;
        $this->loadData();
        session()->flash('message', "{$sent} e-mail(s) envoyé(s) avec succès.");
    }

    public function showEmailPreview(): void
    {
        if (! $this->activeSeason) {
            return;
        }

        $request = $this->getPickupFamiliesQuery()
            ->with(['family', 'children' => fn ($q) => $this->whereGiftToPickUp($q)])
            ->first();

        if (! $request) {
            $this->previewHtml = '<p>Aucune famille à prévisualiser.</p>';
            $this->showPreview = true;

            return;
        }

        $mail = new GiftReceivedMail($request, $this->activeSeason);
        $this->previewHtml = $mail->render();
        $this->showPreview = true;
    }

    public function closePreview(): void
    {
        $this->showPreview = false;
        $this->previewHtml = null;
    }

    /**
     * Get gift requests with gifts to pick up (printed or received children) for the active season:
     * a printed gift not yet marked received is considered received.
     */
    protected function getPickupFamiliesQuery()
    {
        return GiftRequest::withGiftsToPickUp($this->activeSeason);
    }

    /**
     * Restrict a children query to the gifts to pick up (GiftRequest::PICKUP_CHILD_STATUSES).
     */
    protected function whereGiftToPickUp($query)
    {
        return $query->whereIn('status', GiftRequest::PICKUP_CHILD_STATUSES);
    }

    public function render()
    {
        $families = collect();

        if ($this->activeSeason) {
            // Families with a printed card: those still to pick up and those that already got every gift
            $families = GiftRequest::withPrintedCards($this->activeSeason)
                ->with(['family' => function ($q) {
                    $q->select('id', 'first_name', 'last_name', 'email');
                }])
                ->withCount([
                    'children as gifts_count' => fn ($q) => $q->whereIn('status', GiftRequest::PRINTED_CHILD_STATUSES),
                    'children as given_count' => fn ($q) => $q->where('status', Child::STATUS_GIVEN),
                ])
                ->withMax(['children as last_confirmation_email' => fn ($q) => $q->whereIn('status', GiftRequest::PRINTED_CHILD_STATUSES)], 'confirmation_email_sent_at')
                // Sorted by slot (families without a slot last), then by family number
                ->orderByRaw('slot_start_datetime IS NULL')
                ->orderBy('slot_start_datetime')
                ->orderBy('family_number')
                ->get()
                ->map(function (GiftRequest $request) {
                    return [
                        'family_id' => $request->family->id,
                        'family_number' => $request->family_number,
                        'family_name' => $request->family->full_name,
                        'family_email' => $request->family->email,
                        'children_count' => $request->gifts_count,
                        'given_count' => $request->given_count,
                        'all_given' => $request->given_count === $request->gifts_count,
                        'slot_date' => $request->slot_start_datetime?->format('d/m/Y'),
                        'slot_start' => $request->slot_start_datetime?->format('H:i'),
                        'slot_end' => $request->slot_end_datetime?->format('H:i'),
                        'last_email' => $request->last_confirmation_email ? Carbon::parse($request->last_confirmation_email) : null,
                    ];
                });
        }

        return view('livewire.admin.send-confirmations', [
            'families' => $families,
            'givenFamiliesCount' => $families->where('all_given', true)->count(),
        ]);
    }
}
