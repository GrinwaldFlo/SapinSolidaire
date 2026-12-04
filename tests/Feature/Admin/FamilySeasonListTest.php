<?php

use App\Livewire\Admin\Reminders;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    Role::firstOrCreate(['name' => Role::ADMIN]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);

    $this->season2024 = Season::create(['name' => 'Noël 2024', 'start_date' => '2024-11-01', 'end_date' => '2024-12-31']);
    $this->season2025 = Season::create(['name' => 'Noël 2025', 'start_date' => '2025-11-01', 'end_date' => '2025-12-31']);
    $this->season2026 = Season::create(['name' => 'Noël 2026', 'start_date' => '2026-11-01', 'end_date' => '2026-12-31']);

    $this->makeFamily = function (string $lastName, array $seasons, string $status = GiftRequest::STATUS_VALIDATED): Family {
        $family = Family::create([
            'email' => strtolower($lastName).'@example.com',
            'first_name' => 'Prénom'.$lastName,
            'last_name' => $lastName,
            'street_name' => 'Rue de la Gare',
            'house_no' => '1',
            'postal_code' => '1000',
            'city' => 'Lausanne',
            'phone' => '0791234567',
        ]);

        foreach ($seasons as $season) {
            GiftRequest::create(['family_id' => $family->id, 'season_id' => $season->id, 'status' => $status]);
        }

        return $family;
    };

    ($this->makeFamily)('Ancienne', [$this->season2024]);
    ($this->makeFamily)('Fidele', [$this->season2024, $this->season2025, $this->season2026]);
    ($this->makeFamily)('Recente', [$this->season2025, $this->season2026], GiftRequest::STATUS_REJECTED_FINAL);
    ($this->makeFamily)('Inscrite', []);
});

test('lists every family with name, first name and email when no season is checked', function () {
    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_FAMILIES)
        ->assertSee('Familles par saison (4)')
        ->assertSeeInOrder(['Ancienne', 'Fidele', 'Inscrite', 'Recente'])
        ->assertSee('PrénomFidele')
        ->assertSee('fidele@example.com');
});

test('checked seasons are combined: only families with a request in each of them are listed', function () {
    $component = Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_FAMILIES)
        ->set('familySeasonIds', [$this->season2025->id])
        ->assertSee('Familles par saison (2)')
        ->assertSee('fidele@example.com')
        ->assertSee('recente@example.com')
        ->assertDontSee('ancienne@example.com')
        ->assertDontSee('inscrite@example.com');

    $component->set('familySeasonIds', [$this->season2024->id, $this->season2025->id])
        ->assertSee('Familles par saison (1)')
        ->assertSee('fidele@example.com')
        ->assertDontSee('recente@example.com')
        ->assertDontSee('ancienne@example.com');
});

test('the families tab works without an active season', function () {
    $this->season2026->update(['end_date' => now()->subDay()]);

    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_FAMILIES)
        ->assertDontSee('Aucune saison n\'est actuellement active', false)
        ->assertSee('fidele@example.com')
        ->set('tab', Reminders::LIST_REQUESTS)
        ->assertSee('Aucune saison n\'est actuellement active', false);
});

test('the family list is paginated and the page resets when the filter changes', function () {
    foreach (range(1, Reminders::FAMILIES_PER_PAGE) as $i) {
        ($this->makeFamily)('Zz'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), [$this->season2026]);
    }

    Livewire::actingAs($this->admin)->test(Reminders::class)
        ->set('tab', Reminders::LIST_FAMILIES)
        ->assertDontSee('zz050@example.com')
        ->call('nextPage')
        ->assertSee('zz050@example.com')
        ->set('familySeasonIds', [$this->season2024->id])
        ->assertSee('ancienne@example.com');
});
