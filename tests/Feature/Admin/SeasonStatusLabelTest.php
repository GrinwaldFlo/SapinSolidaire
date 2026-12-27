<?php

use App\Livewire\Admin\SeasonManagement;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use Livewire\Livewire;

test('the seasons page shows the right status on every day of the season', function (string $today, bool $active, bool $future) {
    $this->travelTo("{$today} 10:00:00");
    $season = Season::create(['name' => 'Noël', 'start_date' => '2026-11-10', 'end_date' => '2026-12-20'])->refresh();

    expect($season->isActive())->toBe($active)
        ->and($season->isFuture())->toBe($future);

    Role::firstOrCreate(['name' => Role::ADMIN]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::ADMIN);

    $page = Livewire::actingAs($admin)->test(SeasonManagement::class);
    $label = $active ? 'Active' : ($future ? 'À venir' : 'Terminée');
    expect($page->html())->toMatch('/<span[^>]*>\s*'.$label.'\s*<\/span>/u');
})->with([
    'day before' => ['2026-11-09', false, true],
    'first day' => ['2026-11-10', true, false],
    'middle' => ['2026-12-01', true, false],
    'last day' => ['2026-12-20', true, false],
    'day after' => ['2026-12-21', false, false],
]);
