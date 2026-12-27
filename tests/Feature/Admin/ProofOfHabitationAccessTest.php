<?php

use App\Livewire\Admin\FamilyValidation;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    Storage::disk('local')->put('proofs/proof.jpg', 'image-content');

    $this->season = Season::create([
        'name' => 'Noël 2026',
        'start_date' => now()->subDays(10),
        'end_date' => now()->addDays(30),
    ]);

    $family = Family::create([
        'email' => 'family@example.com',
        'first_name' => 'Jean',
        'last_name' => 'Dupont',
        'street_name' => 'Rue de la Gare',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '0791234567',
    ]);

    $this->giftRequest = GiftRequest::create([
        'family_id' => $family->id,
        'season_id' => $this->season->id,
        'status' => GiftRequest::STATUS_PENDING,
        'proof_of_habitation_path' => 'proofs/proof.jpg',
    ]);
});

function userWithRole(string $role): User
{
    Role::firstOrCreate(['name' => $role]);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

test('proof of habitation is shown on the family validation page', function () {
    Livewire::actingAs(userWithRole(Role::FAMILY_VALIDATOR))->test(FamilyValidation::class)
        ->assertSee('Justificatif de domicile :')
        ->assertSee(route('admin.proof-of-habitation', $this->giftRequest), false);
});

test('roles validating families can open the proof of habitation', function (string $role) {
    $this->actingAsVerified(userWithRole($role))
        ->get(route('admin.proof-of-habitation', $this->giftRequest))
        ->assertOk();
})->with([Role::FAMILY_VALIDATOR, Role::VALIDATOR, Role::ADMIN]);

test('other roles cannot open the proof of habitation', function (string $role) {
    $this->actingAsVerified(userWithRole($role))
        ->get(route('admin.proof-of-habitation', $this->giftRequest))
        ->assertForbidden();
})->with([Role::ORGANIZER, Role::RECEPTION]);

test('nobody can open a proof of habitation of another season', function (string $role, int $startsIn, int $endsIn) {
    $this->season->update(['start_date' => now()->addDays($startsIn), 'end_date' => now()->addDays($endsIn)]);
    // Another season is active: having one is not enough
    if ($endsIn < -1) {
        Season::create(['name' => 'Saison en cours', 'start_date' => now()->subDay(), 'end_date' => now()->addDays(10)]);
    }

    $this->actingAsVerified(userWithRole($role))
        ->get(route('admin.proof-of-habitation', $this->giftRequest))
        ->assertNotFound();
})->with([Role::FAMILY_VALIDATOR, Role::VALIDATOR, Role::ADMIN])->with([
    'past, another one active' => [-400, -360],
    'ended yesterday' => [-30, -1],
    'future' => [5, 30],
]);

test('the proof of habitation can be opened on the first and last day of the season', function (int $startsIn, int $endsIn) {
    // Dates without time, as MariaDB stores them (SQLite would keep the time given by the model)
    Season::whereKey($this->season->id)->toBase()->update([
        'start_date' => now()->addDays($startsIn)->toDateString(),
        'end_date' => now()->addDays($endsIn)->toDateString(),
    ]);

    $this->actingAsVerified(userWithRole(Role::VALIDATOR))
        ->get(route('admin.proof-of-habitation', $this->giftRequest))
        ->assertOk();
})->with(['first day' => [0, 30], 'last day' => [-30, 0]]);
