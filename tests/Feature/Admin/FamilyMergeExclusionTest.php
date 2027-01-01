<?php

use App\Livewire\Admin\FamilyDuplicates;
use App\Models\AdminActionLog;
use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use App\Services\FamilyDuplicateService;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

/**
 * Exclusion on a duplicate merge: the admin chooses the exclusion state of the merged family
 * (kept family's state by default), and its active-season request follows that state.
 */
beforeEach(function () {
    Cache::flush();
    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);

    $this->pastSeason = Season::create([
        'name' => 'Saison 2025',
        'start_date' => now()->subYear()->subDays(10),
        'end_date' => now()->subYear()->addDays(20),
    ]);
    $this->season = Season::create([
        'name' => 'Saison 2026',
        'start_date' => now()->subDays(10),
        'end_date' => now()->addDays(20),
        'modification_deadline' => now()->addDays(20),
    ]);

    $this->makeFamily = fn (string $email) => Family::create([
        'email' => $email,
        'first_name' => 'Danijel',
        'last_name' => 'Petrovic',
        'street_name' => 'Rue Centrale',
        'house_no' => '1',
        'postal_code' => '1400',
        'city' => 'Yverdon-les-Bains',
        'phone' => '+41791234567',
    ]);

    // Kept family: registered again this season, validated and printed
    $this->kept = ($this->makeFamily)('nouvelle@example.com');
    $this->activeRequest = GiftRequest::create([
        'family_id' => $this->kept->id,
        'season_id' => $this->season->id,
        'family_number' => 92,
        'status' => GiftRequest::STATUS_VALIDATED,
    ]);
    $this->printed = Child::create([
        'gift_request_id' => $this->activeRequest->id,
        'first_name' => 'Elena',
        'gender' => Child::GENDER_GIRL,
        'birth_year' => 2017,
        'gift' => 'Enceinte karaoké',
        'status' => Child::STATUS_PRINTED,
        'child_number' => 1,
        'code' => '092/1',
    ]);

    // Removed family: old record, excluded for not picking up its gifts
    $this->removed = ($this->makeFamily)('ancienne@example.com');
    GiftRequest::create([
        'family_id' => $this->removed->id,
        'season_id' => $this->pastSeason->id,
        'family_number' => 186,
        'status' => GiftRequest::STATUS_VALIDATED,
    ]);
    $this->removed->exclude('Cadeaux non retirés');
    $this->excludedAt = $this->removed->fresh()->excluded_at;
});

test('by default the merged family keeps its own exclusion state and its request', function () {
    $outcome = app(FamilyDuplicateService::class)->merge($this->kept, $this->removed);

    expect($outcome)->toBeNull()
        ->and($this->kept->fresh()->isExcluded())->toBeFalse()
        ->and($this->activeRequest->fresh()->status)->toBe(GiftRequest::STATUS_VALIDATED)
        ->and($this->printed->fresh()->status)->toBe(Child::STATUS_PRINTED)
        ->and($this->printed->fresh()->code)->toBe('092/1');
});

test('choosing the other exclusion finally rejects the active request and frees its numbers', function () {
    $outcome = app(FamilyDuplicateService::class)->merge($this->kept, $this->removed, [FamilyDuplicateService::EXCLUSION_FIELD]);

    $family = $this->kept->fresh();
    $request = $this->activeRequest->fresh();
    $child = $this->printed->fresh();

    expect($outcome)->toBe(FamilyDuplicateService::MERGE_REQUEST_REJECTED)
        ->and($family->isExcluded())->toBeTrue()
        ->and($family->exclusion_reason)->toBe('Cadeaux non retirés')
        ->and($family->excluded_at->equalTo($this->excludedAt))->toBeTrue()
        ->and($request->status)->toBe(GiftRequest::STATUS_REJECTED_FINAL)
        ->and($request->family_number)->toBeNull()
        ->and($child->status)->toBe(Child::STATUS_REJECTED_FINAL)
        ->and($child->code)->toBeNull();
});

test('choosing a non excluded state reopens a finally rejected active request', function () {
    // Kept family excluded with its active request finally rejected, removed family not excluded
    $this->activeRequest->fresh()->rejectFinally('Refus');
    $this->removed->clearExclusion();

    $outcome = app(FamilyDuplicateService::class)->merge($this->kept, $this->removed, [FamilyDuplicateService::EXCLUSION_FIELD]);

    expect($outcome)->toBe(FamilyDuplicateService::MERGE_REQUEST_REOPENED)
        ->and($this->kept->fresh()->isExcluded())->toBeFalse()
        ->and($this->activeRequest->fresh()->status)->toBe(GiftRequest::STATUS_PENDING)
        ->and($this->printed->fresh()->status)->toBe(Child::STATUS_PENDING);
});

test('the merge dialog shows the family statuses and warns before excluding', function () {
    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('openMerge', $this->kept->id, $this->removed->id)
        ->assertSet('keepSide', 'A')
        ->assertSee('Non exclue')
        ->assertSee('Exclue depuis le '.$this->excludedAt->format('d.m.Y'))
        ->assertSee('Validé')
        ->assertDontSee('La famille fusionnée sera exclue');

    $component->set('overrideFields', [FamilyDuplicateService::EXCLUSION_FIELD])
        ->assertSee('La famille fusionnée sera exclue')
        ->assertSee('Attention : des cartes cadeau sont déjà imprimées')
        ->assertSee('Elena — 092/1');
});

test('confirming a merge that excludes the family logs the final rejection', function () {
    Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('openMerge', $this->kept->id, $this->removed->id)
        ->set('overrideFields', [FamilyDuplicateService::EXCLUSION_FIELD])
        ->call('confirmMerge');

    expect($this->activeRequest->fresh()->status)->toBe(GiftRequest::STATUS_REJECTED_FINAL)
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_FAMILY_EXCLUDED)
            ->where('gift_request_id', $this->activeRequest->id)->exists())->toBeTrue();
});

test('the merged family can take the email of the removed one', function () {
    Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('openMerge', $this->kept->id, $this->removed->id)
        ->set('overrideFields', ['email'])
        ->call('confirmMerge')
        ->assertHasNoErrors();

    expect($this->kept->fresh()->email)->toBe('ancienne@example.com')
        ->and($this->removed->fresh())->toBeNull()
        ->and($this->kept->giftRequests()->count())->toBe(2)
        ->and($this->printed->fresh()->code)->toBe('092/1');
});

test('every merge is logged with both families and the fields taken from the removed one', function () {
    $this->removed->update(['first_name' => 'Dan', 'phone' => '+41790000000']);

    Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('openMerge', $this->kept->id, $this->removed->id)
        ->set('overrideFields', ['first_name', 'phone', 'unknown'])
        ->call('confirmMerge');

    $log = AdminActionLog::where('action_type', AdminActionLog::ACTION_FAMILY_MERGED)->sole();

    expect($log->user_id)->toBe($this->admin->id)
        ->and($log->family_id)->toBe($this->kept->id)
        ->and($log->description)->toBe('Familles fusionnées: Dan Petrovic (ancienne@example.com) supprimée, '
            .'Danijel Petrovic (nouvelle@example.com) conservée (repris de la famille supprimée: Prénom, Téléphone)')
        ->and(AdminActionLog::count())->toBe(1);
});

test('the command lifts the exclusion of families excluded with an active request', function () {
    // State left by the former merge: exclusion carried over, request still validated
    $this->kept->exclude('Cadeaux non retirés');

    // An excluded family whose active request is finally rejected is consistent: left as is
    $refused = ($this->makeFamily)('refusee@example.com');
    GiftRequest::create([
        'family_id' => $refused->id,
        'season_id' => $this->season->id,
        'status' => GiftRequest::STATUS_REJECTED_FINAL,
    ]);
    $refused->exclude('Fraude');

    $this->artisan('families:lift-exclusions-with-active-request', ['--dry-run' => true])->assertSuccessful();
    expect($this->kept->fresh()->isExcluded())->toBeTrue();

    $this->artisan('families:lift-exclusions-with-active-request')
        ->expectsOutputToContain('1 famille(s) corrigée(s).')
        ->assertSuccessful();

    expect($this->kept->fresh()->isExcluded())->toBeFalse()
        ->and($this->activeRequest->fresh()->status)->toBe(GiftRequest::STATUS_VALIDATED)
        ->and($this->printed->fresh()->code)->toBe('092/1')
        ->and($refused->fresh()->isExcluded())->toBeTrue()
        ->and($this->removed->fresh()->isExcluded())->toBeTrue()
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_FAMILY_STATUS_RESET)
            ->where('family_id', $this->kept->id)->exists())->toBeTrue();

    $this->artisan('families:lift-exclusions-with-active-request')
        ->expectsOutputToContain('Aucune famille exclue avec une demande active.')
        ->assertSuccessful();
});
