<?php

use App\Livewire\Admin\FamilyDuplicates;
use App\Models\Family;
use App\Models\FamilyDuplicateDismissal;
use App\Models\Role;
use App\Models\User;
use App\Services\FamilyDuplicateService;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;

function duplicateFamily(string $email, string $lastName = 'Martin'): Family
{
    return Family::create([
        'email' => $email,
        'first_name' => 'Paul',
        'last_name' => $lastName,
        'street_name' => 'Rue Centrale',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '+41791234567',
    ]);
}

beforeEach(function () {
    Cache::flush();
    Role::firstOrCreate(['name' => Role::ADMIN]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);

    $this->familyA = duplicateFamily('paul.martin@example.com');
    $this->familyB = duplicateFamily('p.martin@example.com');
    $this->other = duplicateFamily('paul.martin2@example.com');
});

it('stores a dismissed pair and leaves it out of the next scans', function () {
    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('scan');

    expect($component->viewData('pairs'))->toHaveCount(3);

    $component->call('dismissPair', $this->familyB->id, $this->familyA->id);

    expect(FamilyDuplicateDismissal::count())->toBe(1)
        ->and(FamilyDuplicateDismissal::first()->user_id)->toBe($this->admin->id)
        ->and($component->viewData('pairs'))->toHaveCount(2);

    // A new page (new component) keeps the pair ignored.
    $pairs = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('scan')
        ->viewData('pairs');

    $keys = $pairs->map(fn ($pair) => FamilyDuplicateDismissal::pairKey($pair['familyA']['id'], $pair['familyB']['id']));

    expect($pairs)->toHaveCount(2)
        ->and($keys)->not->toContain(FamilyDuplicateDismissal::pairKey($this->familyA->id, $this->familyB->id));
});

it('ignores the order of the two families of a pair', function () {
    FamilyDuplicateDismissal::dismiss($this->familyA->id, $this->familyB->id);
    FamilyDuplicateDismissal::dismiss($this->familyB->id, $this->familyA->id);

    expect(FamilyDuplicateDismissal::count())->toBe(1);

    $pairs = app(FamilyDuplicateService::class)->findDuplicates(50);
    $dismissedKey = FamilyDuplicateDismissal::pairKey($this->familyA->id, $this->familyB->id);

    expect($pairs)->toHaveCount(2)
        ->and($pairs->contains(fn ($pair) => FamilyDuplicateDismissal::pairKey($pair['familyA']->id, $pair['familyB']->id) === $dismissedKey))->toBeFalse();
});

it('refuses to dismiss a pair that is not in the scan results', function () {
    $stranger = Family::create([
        'email' => 'someone@example.com',
        'first_name' => 'Zoé',
        'last_name' => 'Kowalczyk',
        'street_name' => 'Avenue des Alpes',
        'house_no' => '42',
        'postal_code' => '1950',
        'city' => 'Sion',
        'phone' => '+41270000000',
    ]);

    Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('dismissPair', $this->familyA->id, $this->familyB->id)
        ->call('scan')
        ->call('dismissPair', $this->familyA->id, $stranger->id);

    expect(FamilyDuplicateDismissal::count())->toBe(0);
});

it('deletes the dismissal with its family', function () {
    FamilyDuplicateDismissal::dismiss($this->familyA->id, $this->familyB->id);

    $this->familyB->delete();

    expect(FamilyDuplicateDismissal::count())->toBe(0);
});

it('lists the ignored pairs only when unfolded', function () {
    FamilyDuplicateDismissal::dismiss($this->familyA->id, $this->familyB->id, $this->admin->id);

    $component = Livewire::actingAs($this->admin)->test(FamilyDuplicates::class);

    expect($component->viewData('dismissedCount'))->toBe(1)
        ->and($component->viewData('dismissals'))->toBeEmpty();

    $component->toggle('showDismissed')
        ->assertSee('paul.martin@example.com')
        ->assertSee('p.martin@example.com')
        ->assertSee('Restaurer');

    expect($component->viewData('dismissals'))->toHaveCount(1);
});

it('restores an ignored pair into the current results', function () {
    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('scan')
        ->call('dismissPair', $this->familyA->id, $this->familyB->id);

    expect($component->viewData('pairs'))->toHaveCount(2);

    $component->call('restorePair', FamilyDuplicateDismissal::first()->id);

    $pairs = $component->viewData('pairs');

    expect(FamilyDuplicateDismissal::count())->toBe(0)
        ->and($pairs)->toHaveCount(3)
        ->and($pairs->pluck('score')->all())->toBe($pairs->pluck('score')->sortDesc()->values()->all());
});

it('restores an ignored pair for the next scan when no scan was run', function () {
    $dismissal = FamilyDuplicateDismissal::dismiss($this->familyA->id, $this->familyB->id);

    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('restorePair', $dismissal->id);

    expect(FamilyDuplicateDismissal::count())->toBe(0)
        ->and($component->viewData('pairs'))->toBeNull();

    expect($component->call('scan')->viewData('pairs'))->toHaveCount(3);
});

it('does not put back a restored pair below the threshold', function () {
    $stranger = Family::create([
        'email' => 'someone@example.com',
        'first_name' => 'Zoé',
        'last_name' => 'Kowalczyk',
        'street_name' => 'Avenue des Alpes',
        'house_no' => '42',
        'postal_code' => '1950',
        'city' => 'Sion',
        'phone' => '+41270000000',
    ]);
    $dismissal = FamilyDuplicateDismissal::dismiss($this->familyA->id, $stranger->id);

    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('scan')
        ->call('restorePair', $dismissal->id);

    expect(FamilyDuplicateDismissal::count())->toBe(0)
        ->and($component->viewData('pairs'))->toHaveCount(3);
});

it('ignores the pair from the merge modal and closes it', function () {
    $component = Livewire::actingAs($this->admin)
        ->test(FamilyDuplicates::class)
        ->call('scan')
        ->assertSee('Fusionner…')
        ->call('openMerge', $this->familyA->id, $this->familyB->id)
        ->assertSet('showMergeModal', true)
        ->call('dismissCurrentPair')
        ->assertSet('showMergeModal', false)
        ->assertSet('familyAId', null);

    expect(FamilyDuplicateDismissal::count())->toBe(1)
        ->and(FamilyDuplicateDismissal::first()->user_id)->toBe($this->admin->id)
        ->and($component->viewData('pairs'))->toHaveCount(2)
        ->and(Family::count())->toBe(3);
});
