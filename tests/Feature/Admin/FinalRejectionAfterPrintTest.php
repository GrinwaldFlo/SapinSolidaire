<?php

use App\Livewire\Admin\FamilyManagement;
use App\Livewire\Admin\FamilyValidation;
use App\Livewire\Admin\GiftDelivery;
use App\Livewire\Admin\GiftReception;
use App\Livewire\Admin\SendConfirmations;
use App\Mail\GiftReceivedMail;
use App\Models\AdminActionLog;
use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use App\Services\SlotAssignmentService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\View;
use Livewire\Livewire;

/**
 * A family finally rejected after its gift cards were printed: every child is finally rejected,
 * its numbers / codes / pickup slot are freed (reused by the next print), and it is left out of
 * the reception, the delivery, the setup listing, the planning and the confirmation emails.
 */
beforeEach(function () {
    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);
    $this->actingAs($this->admin);

    $this->season = Season::create([
        'name' => 'Noël 2026',
        'start_date' => now()->subDays(10),
        'end_date' => now()->addDays(20),
        'modification_deadline' => now()->addDays(20),
    ]);

    $this->createRequest = function (string $name, int $familyNumber, string $status): GiftRequest {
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

        return GiftRequest::create([
            'family_id' => $family->id,
            'season_id' => $this->season->id,
            'family_number' => $familyNumber,
            'status' => $status,
            'slot_start_datetime' => now()->addDays(5)->setTime(10, 0),
            'slot_end_datetime' => now()->addDays(5)->setTime(10, 15),
        ]);
    };

    $this->createChild = fn (GiftRequest $request, int $childNumber, string $status) => Child::create([
        'gift_request_id' => $request->id,
        'first_name' => 'Enfant '.$childNumber,
        'gender' => Child::GENDER_GIRL,
        'birth_year' => 2018,
        'gift' => 'Vélo',
        'status' => $status,
        'child_number' => $childNumber,
        'code' => sprintf('Y%04d/%d', $request->family_number, $childNumber),
    ]);

    // Family 2, printed, to be excluded; family 1 and 3 keep their gifts
    $this->kept = ($this->createRequest)('Martin', 1, GiftRequest::STATUS_VALIDATED);
    ($this->createChild)($this->kept, 1, Child::STATUS_RECEIVED);

    $this->excluded = ($this->createRequest)('Dupont', 2, GiftRequest::STATUS_VALIDATED);
    $this->printed = ($this->createChild)($this->excluded, 1, Child::STATUS_PRINTED);
    $this->received = ($this->createChild)($this->excluded, 2, Child::STATUS_RECEIVED);
    $this->given = ($this->createChild)($this->excluded, 3, Child::STATUS_GIVEN);

    $last = ($this->createRequest)('Bernard', 3, GiftRequest::STATUS_VALIDATED);
    ($this->createChild)($last, 1, Child::STATUS_PRINTED);

    $this->expectReleased = function (string $comment): void {
        foreach ([$this->printed, $this->received, $this->given] as $child) {
            $child->refresh();
            expect($child->status)->toBe(Child::STATUS_REJECTED_FINAL)
                ->and($child->child_number)->toBeNull()
                ->and($child->code)->toBeNull()
                ->and($child->rejection_comment)->toBe($comment);
        }

        $request = $this->excluded->fresh();
        expect($request->status)->toBe(GiftRequest::STATUS_REJECTED_FINAL)
            ->and($request->family_number)->toBeNull()
            ->and($request->slot_start_datetime)->toBeNull()
            ->and($request->slot_end_datetime)->toBeNull()
            ->and($request->family->fresh()->isExcluded())->toBeTrue();
    };

    // Legacy state: finally rejected before this rule, printed children kept with their numbers
    $this->legacyFinalRejection = function (): void {
        GiftRequest::whereKey($this->excluded->id)->update([
            'status' => GiftRequest::STATUS_REJECTED_FINAL,
            'rejection_comment' => 'Fraude avérée',
        ]);
        $this->excluded->family->exclude('Fraude avérée');
    };
});

test('excluding a family after print rejects every child and frees its numbers', function () {
    Livewire::test(FamilyManagement::class)
        ->set('exclusionReasons.'.$this->excluded->family_id, 'Fraude avérée')
        ->call('applyAction', $this->excluded->family_id, 'exclude');

    ($this->expectReleased)('Fraude avérée');
});

test('final rejection on family validation after print rejects every child and frees its numbers', function () {
    Mail::fake();
    // A printed family that edited its data goes back to family validation
    $this->excluded->update(['status' => GiftRequest::STATUS_PENDING]);

    $comment = 'Refus définitif : la famille habite hors de la région.';
    Livewire::test(FamilyValidation::class)
        ->call('openRejectionModal', true)
        ->set('rejectionComment', $comment)
        ->call('confirmRejection');

    ($this->expectReleased)($comment);
});

test('the freed family number is given to the next printed family', function () {
    $this->excluded->fresh()->rejectFinally('Fraude');

    $newRequest = ($this->createRequest)('Nouvelle', 1, GiftRequest::STATUS_VALIDATED);
    $newRequest->update(['family_number' => null]);
    $child = Child::create([
        'gift_request_id' => $newRequest->id,
        'first_name' => 'Lina',
        'gender' => Child::GENDER_GIRL,
        'birth_year' => 2019,
        'gift' => 'Puzzle',
        'status' => Child::STATUS_VALIDATED,
    ]);

    $child->assignChildNumberAndCode();

    expect($newRequest->fresh()->family_number)->toBe(2)
        ->and($child->fresh()->child_number)->toBe(1);
});

test('a finally rejected family is left out of the setup listing', function () {
    ($this->legacyFinalRejection)();

    $pages = null;
    View::composer('pdf.delivery-setup-listing', function ($view) use (&$pages) {
        $pages = $view->getData()['pages'];
    });

    Livewire::test(GiftDelivery::class)->call('exportSetupListingPdf')->assertFileDownloaded();

    expect($pages->flatMap(fn (array $page) => $page['rows'])->pluck('family_code')->all())->toBe([1, 3]);
});

test('reception neither lists nor receives a gift of a finally rejected family', function () {
    ($this->legacyFinalRejection)();

    Livewire::test(GiftReception::class)
        ->set('familyNumber', '2')
        ->assertViewHas('children', fn ($children) => $children->isEmpty())
        ->call('markAsReceived', $this->printed->id);

    expect($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED);
});

test('delivery neither lists nor gives a gift of a finally rejected family', function () {
    ($this->legacyFinalRejection)();

    Livewire::test(GiftDelivery::class)
        ->set('searchName', 'Dupont')
        ->assertViewHas('families', fn ($families) => $families->isEmpty())
        ->call('markAsGiven', $this->received->id)
        ->call('markAllAsGiven', $this->excluded->family_id);

    expect($this->received->fresh()->status)->toBe(Child::STATUS_RECEIVED);
});

test('a finally rejected family gets no pickup slot nor confirmation email', function () {
    Mail::fake();
    ($this->legacyFinalRejection)();

    // Martin (received) and Bernard (printed, considered received) remain, Dupont is left out
    expect(app(SlotAssignmentService::class)->getFamiliesNeedingSlots($this->season))->toBe(2);

    Livewire::test(SendConfirmations::class)
        ->assertSet('familyCount', 2)
        ->call('sendEmails');

    Mail::assertQueued(GiftReceivedMail::class, 2);
    Mail::assertQueued(GiftReceivedMail::class, fn ($mail) => $mail->hasTo('martin@example.com'));
    Mail::assertQueued(GiftReceivedMail::class, fn ($mail) => $mail->hasTo('bernard@example.com'));
    Mail::assertNotQueued(GiftReceivedMail::class, fn ($mail) => $mail->hasTo('dupont@example.com'));
    expect($this->printed->fresh()->confirmation_email_sent_at)->toBeNull();
    expect($this->received->fresh()->confirmation_email_sent_at)->toBeNull();
});

test('the command releases the families finally rejected before the rule', function () {
    ($this->legacyFinalRejection)();

    $this->artisan('gift-requests:release-final-rejections', ['--dry-run' => true])->assertSuccessful();
    expect($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED);

    $this->artisan('gift-requests:release-final-rejections')
        ->expectsOutputToContain('1 demande(s) corrigée(s).')
        ->assertSuccessful();

    ($this->expectReleased)('Fraude avérée');
    expect($this->kept->fresh()->family_number)->toBe(1)
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_FINAL_REJECTION_RELEASED)
            ->where('gift_request_id', $this->excluded->id)->exists())->toBeTrue();

    $this->artisan('gift-requests:release-final-rejections')
        ->expectsOutputToContain('Aucune demande refusée définitivement à corriger.')
        ->assertSuccessful();
});

test('the command leaves past seasons untouched', function () {
    ($this->legacyFinalRejection)();
    $this->season->update(['start_date' => now()->subYear(), 'end_date' => now()->subYear()->addMonth()]);

    $this->artisan('gift-requests:release-final-rejections')->assertSuccessful();

    expect($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED)
        ->and($this->excluded->fresh()->family_number)->toBe(2);
});

test('reception and delivery move a child only from the expected status', function () {
    expect(Child::transitionInSeason($this->printed->id, $this->season, Child::STATUS_RECEIVED, Child::STATUS_GIVEN))->toBeFalse()
        ->and($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED);

    // Final rejection committed before the reception click: the click does not overwrite it
    $this->excluded->fresh()->rejectFinally('Fraude');
    Livewire::test(GiftReception::class)->call('markAsReceived', $this->printed->id);
    Livewire::test(GiftDelivery::class)->call('markAsGiven', $this->received->id);

    expect($this->printed->fresh()->status)->toBe(Child::STATUS_REJECTED_FINAL)
        ->and($this->received->fresh()->status)->toBe(Child::STATUS_REJECTED_FINAL);
});

test('delivery gives every received gift of a family at once', function () {
    Livewire::test(GiftDelivery::class)->call('markAllAsGiven', $this->excluded->family_id);

    expect($this->received->fresh()->status)->toBe(Child::STATUS_GIVEN)
        ->and($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED);
});

test('the final rejection modal warns about printed gift cards', function () {
    $this->excluded->update(['status' => GiftRequest::STATUS_PENDING]);

    Livewire::test(FamilyValidation::class)
        ->assertDontSee('des cartes cadeau sont déjà imprimées')
        ->call('openRejectionModal', false)
        ->assertDontSee('des cartes cadeau sont déjà imprimées')
        ->call('closeRejectionModal')
        ->call('openRejectionModal', true)
        ->assertSee('des cartes cadeau sont déjà imprimées')
        ->assertSee('Y0002/1')
        ->assertSee('Y0002/3');
});

test('the family exclusion warns about printed gift cards only when there are some', function () {
    ($this->createRequest)('Sansimpression', 4, GiftRequest::STATUS_VALIDATED);

    Livewire::test(FamilyManagement::class)
        ->set('search', 'Dupont')
        ->assertSee('des cartes cadeau sont déjà imprimées')
        ->assertSee('Y0002/2')
        ->set('search', 'Sansimpression')
        ->assertDontSee('des cartes cadeau sont déjà imprimées');
});
