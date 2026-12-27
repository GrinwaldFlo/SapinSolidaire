<?php

use App\Livewire\Admin\SendConfirmations;
use App\Mail\GiftReceivedMail;
use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use App\Services\SlotAssignmentService;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * Confirmation page: families with gifts to pick up (printed or received children) get a pickup slot
 * and the confirmation email; a printed gift not yet marked received is considered received.
 */
beforeEach(function () {
    Role::firstOrCreate(['name' => Role::ORGANIZER]);
    $organizer = User::factory()->create();
    $organizer->assignRole(Role::ORGANIZER);
    $this->actingAs($organizer);

    $this->season = Season::create([
        'name' => 'Noël 2026',
        'start_date' => now()->subDays(10),
        'end_date' => now()->addDays(20),
        'family_limit_per_slot' => 10,
        'slot_duration_minutes' => 30,
    ]);
    $this->season->pickupSlots()->create([
        'start_datetime' => now()->addDays(5)->setTime(14, 0),
        'end_datetime' => now()->addDays(5)->setTime(16, 0),
    ]);

    $this->familyNumber = 0;

    // One family per name, its children given by status
    $this->createFamily = function (string $name, array $childStatuses): GiftRequest {
        $family = Family::create([
            'email' => strtolower($name).'@example.com',
            'first_name' => 'Anne',
            'last_name' => $name,
            'street_name' => 'Rue de la Gare',
            'house_no' => '1',
            'postal_code' => '1000',
            'city' => 'Lausanne',
            'phone' => '+41791234567',
        ]);

        $request = GiftRequest::create([
            'family_id' => $family->id,
            'season_id' => $this->season->id,
            'family_number' => ++$this->familyNumber,
            'status' => GiftRequest::STATUS_VALIDATED,
        ]);

        foreach ($childStatuses as $index => $status) {
            Child::create([
                'gift_request_id' => $request->id,
                'first_name' => $name.' '.($index + 1),
                'gender' => Child::GENDER_GIRL,
                'birth_year' => 2018,
                'gift' => 'Vélo',
                'status' => $status,
                'child_number' => $index + 1,
                'code' => sprintf('Y%04d/%d', $request->family_number, $index + 1),
            ]);
        }

        return $request;
    };

    $this->received = ($this->createFamily)('Martin', [Child::STATUS_RECEIVED]);
    $this->printed = ($this->createFamily)('Bernard', [Child::STATUS_PRINTED]);
    $this->mixed = ($this->createFamily)('Rossi', [Child::STATUS_PRINTED, Child::STATUS_RECEIVED, Child::STATUS_GIVEN]);
    $this->validated = ($this->createFamily)('Dupont', [Child::STATUS_VALIDATED]);
    $this->given = ($this->createFamily)('Favre', [Child::STATUS_GIVEN]);
});

test('families with a printed card are listed, the others are not; only those to pick up are counted', function () {
    Livewire::test(SendConfirmations::class)
        ->assertSet('familyCount', 3)
        ->assertSee('3 famille(s) avec cadeaux prêts')
        ->assertSee(['Anne Martin', 'Anne Bernard', 'Anne Rossi', 'Anne Favre'])
        ->assertDontSee('Anne Dupont');
});

test('a finally rejected family is not listed, even with a given gift', function () {
    $this->given->update(['status' => GiftRequest::STATUS_REJECTED_FINAL]);

    Livewire::test(SendConfirmations::class)->assertDontSee('Anne Favre');
});

test('printed, received and given children are counted with the pickup progress', function () {
    $families = Livewire::test(SendConfirmations::class)->viewData('families')->keyBy('family_name');

    expect($families['Anne Rossi'])->toMatchArray(['children_count' => 3, 'given_count' => 1, 'all_given' => false])
        ->and($families['Anne Bernard'])->toMatchArray(['children_count' => 1, 'given_count' => 0, 'all_given' => false])
        ->and($families['Anne Favre'])->toMatchArray(['children_count' => 1, 'given_count' => 1, 'all_given' => true]);
});

test('the pickup status and the show / hide option of the families that picked up their gifts are shown', function () {
    Livewire::test(SendConfirmations::class)
        ->assertViewHas('givenFamiliesCount', 1)
        ->assertSee(['Retiré', 'Partiel 1/3', 'À retirer'])
        ->assertSee('Afficher les familles ayant retiré leurs cadeaux (1)')
        ->assertSeeHtml('x-show="showGiven"');
});

test('the show / hide option is not shown when no family picked up its gifts', function () {
    $this->given->delete();
    $this->mixed->children()->where('status', Child::STATUS_GIVEN)->delete();

    Livewire::test(SendConfirmations::class)
        ->assertViewHas('givenFamiliesCount', 0)
        ->assertDontSee('Afficher les familles ayant retiré leurs cadeaux');
});

test('a family name opens the family details dialog', function () {
    Livewire::test(SendConfirmations::class)
        ->assertSeeHtml("showFamilyDetails('{$this->printed->family_id}')")
        ->call('showFamilyDetails', $this->printed->family_id)
        ->assertSet('showFamilyModal', true)
        ->assertSet('selectedFamily.last_name', 'Bernard')
        ->assertSee('bernard@example.com')
        ->call('closeFamilyModal')
        ->assertSet('showFamilyModal', false);
});

test('families with printed or received gifts get a pickup slot', function () {
    expect(app(SlotAssignmentService::class)->getFamiliesNeedingSlots($this->season))->toBe(3);

    Livewire::test(SendConfirmations::class);

    foreach ([$this->received, $this->printed, $this->mixed] as $request) {
        expect($request->fresh()->slot_start_datetime)->not->toBeNull();
    }
    foreach ([$this->validated, $this->given] as $request) {
        expect($request->fresh()->slot_start_datetime)->toBeNull();
    }
});

test('the confirmation email is sent to families with printed or received gifts', function () {
    Mail::fake();

    Livewire::test(SendConfirmations::class)->call('sendEmails');

    Mail::assertQueued(GiftReceivedMail::class, 3);
    foreach (['martin', 'bernard', 'rossi'] as $name) {
        Mail::assertQueued(GiftReceivedMail::class, fn ($mail) => $mail->hasTo($name.'@example.com'));
    }

    $rossi = $this->mixed->children()->get()->keyBy('status');
    expect($rossi[Child::STATUS_PRINTED]->confirmation_email_sent_at)->not->toBeNull()
        ->and($rossi[Child::STATUS_RECEIVED]->confirmation_email_sent_at)->not->toBeNull()
        ->and($rossi[Child::STATUS_GIVEN]->confirmation_email_sent_at)->toBeNull()
        ->and($this->printed->children()->first()->confirmation_email_sent_at)->not->toBeNull()
        ->and($this->validated->children()->first()->confirmation_email_sent_at)->toBeNull();
});

test('a family with only printed gifts can be previewed', function () {
    $this->received->children()->update(['status' => Child::STATUS_GIVEN]);
    $this->mixed->children()->update(['status' => Child::STATUS_GIVEN]);

    Livewire::test(SendConfirmations::class)
        ->assertSet('familyCount', 1)
        ->call('showEmailPreview')
        ->assertSet('showPreview', true)
        ->assertDontSee('Aucune famille à prévisualiser');
});

test('families are assigned to the slots in random order, earliest slots first', function () {
    GiftRequest::query()->delete();
    $this->season->update(['family_limit_per_slot' => 1]);
    $this->season->pickupSlots()->delete();
    $this->season->pickupSlots()->create([
        'start_datetime' => now()->addDays(5)->setTime(14, 0),
        'end_datetime' => now()->addDays(5)->setTime(21, 0),
    ]);

    // Created in order: without shuffling, the slots would follow this order
    $requests = collect(range(1, 12))
        ->map(fn (int $index) => ($this->createFamily)('Famille'.$index, [Child::STATUS_RECEIVED]));

    expect(app(SlotAssignmentService::class)->assignUnassigned($this->season))->toBe(12);

    $slots = $requests->map(fn (GiftRequest $request) => $request->fresh()->slot_start_datetime->format('H:i'));

    // The 12 earliest sub-slots of 30 minutes are used (14:00 to 19:30), one family each
    expect($slots->sort()->values()->all())->toBe(
        collect(range(0, 11))->map(fn (int $i) => now()->setTime(14, 0)->addMinutes(30 * $i)->format('H:i'))->all()
    )
        // 1 chance in 12! that a random order matches the creation order
        ->and($slots->all())->not->toBe($slots->sort()->values()->all());
});

test('the list shows the family number and is sorted by slot, families without a slot last', function () {
    $day = now()->addDays(5);
    $this->received->update(['slot_start_datetime' => $day->copy()->setTime(15, 0), 'slot_end_datetime' => $day->copy()->setTime(15, 30)]);
    $this->mixed->update(['slot_start_datetime' => $day->copy()->setTime(14, 0), 'slot_end_datetime' => $day->copy()->setTime(14, 30)]);
    // Bernard keeps no slot: the slots are full
    $this->season->update(['family_limit_per_slot' => 1]);
    $this->season->pickupSlots()->delete();
    $this->season->pickupSlots()->create(['start_datetime' => $day->copy()->setTime(14, 0), 'end_datetime' => $day->copy()->setTime(14, 30)]);
    $this->season->pickupSlots()->create(['start_datetime' => $day->copy()->setTime(15, 0), 'end_datetime' => $day->copy()->setTime(15, 30)]);

    $families = Livewire::test(SendConfirmations::class)
        ->assertSeeHtml('N° famille')
        ->viewData('families');

    expect($families->pluck('family_name')->all())->toBe(['Anne Rossi', 'Anne Martin', 'Anne Bernard', 'Anne Favre'])
        ->and($families->pluck('family_number')->all())->toBe([
            $this->mixed->family_number, $this->received->family_number, $this->printed->family_number, $this->given->family_number,
        ])
        ->and($families->last()['slot_start'])->toBeNull();
});

test('the slots can be recalculated while no confirmation email was sent', function () {
    Livewire::test(SendConfirmations::class)
        ->assertSet('confirmationsSent', false)
        ->assertSee('Recalculer les créneaux')
        ->call('recalculateSlots')
        ->assertSee('Créneaux recalculés : 3 famille(s) assignée(s).');
});

test('the recalculation is hidden once a confirmation email was sent', function () {
    Mail::fake();

    Livewire::test(SendConfirmations::class)
        ->call('sendEmails')
        ->assertSet('confirmationsSent', true)
        ->assertDontSee('Recalculer les créneaux')
        ->assertSee('les créneaux ne peuvent plus être recalculés');
});

test('the recalculation is refused once a confirmation email was sent, even from a stale page', function () {
    $component = Livewire::test(SendConfirmations::class)->assertSet('confirmationsSent', false);
    $slots = GiftRequest::pluck('slot_start_datetime', 'id')->map(fn ($slot) => (string) $slot)->all();

    // Another organizer sends the emails meanwhile
    $this->received->children()->update(['confirmation_email_sent_at' => now()]);

    $component->call('recalculateSlots')
        ->assertSet('confirmationsSent', true)
        ->assertSee('Les créneaux ne peuvent plus être recalculés')
        ->assertDontSee('Créneaux recalculés');

    expect(GiftRequest::pluck('slot_start_datetime', 'id')->map(fn ($slot) => (string) $slot)->all())->toBe($slots);
});

test('a confirmation email of another season does not block the recalculation', function () {
    $other = Season::create(['name' => 'Noël 2025', 'start_date' => now()->subYear(), 'end_date' => now()->subYear()->addMonth()]);
    $this->received->update(['season_id' => $other->id]);
    $this->received->children()->update(['confirmation_email_sent_at' => now()->subYear()]);

    Livewire::test(SendConfirmations::class)
        ->assertSet('confirmationsSent', false)
        ->assertSee('Recalculer les créneaux');
});

test('sending the emails asks for a confirmation, warning about a new send once emails were sent', function () {
    Mail::fake();

    Livewire::test(SendConfirmations::class)
        ->assertSeeHtml('wire:confirm="Envoyer l\'e-mail de confirmation à 3 famille(s) ?"')
        ->call('sendEmails')
        ->assertSeeHtml('Des e-mails ont déjà été envoyés : toutes ces familles le recevront à nouveau.');
});

test('the page refreshes itself and picks up the gifts handed over in the meantime', function () {
    $component = Livewire::test(SendConfirmations::class)
        ->assertSeeHtml('wire:poll.'.SendConfirmations::REFRESH_SECONDS.'s="refreshList"')
        ->assertSeeInOrder(['Convocations', 'Liste des familles', 'Page actualisée automatiquement toutes les '.SendConfirmations::REFRESH_SECONDS.' secondes.'])
        ->assertSet('familyCount', 3);

    // Reception hands over Bernard's gift meanwhile
    $this->printed->children()->update(['status' => Child::STATUS_GIVEN]);

    $component->call('refreshList')
        ->assertSet('familyCount', 2)
        ->assertViewHas('givenFamiliesCount', 2);
});

test('the header holding the actions is collapsed by default', function () {
    Livewire::test(SendConfirmations::class)
        ->assertSeeHtml('x-data="{ open: false }"')
        ->assertSeeHtml('id="confirmation-actions" class="collapsible-body" x-show="open" x-cloak')
        ->assertSee('Envoyer les e-mails');
});
