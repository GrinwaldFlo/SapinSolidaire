<?php

use App\Livewire\Admin\Statistics;
use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\Setting;
use App\Models\User;
use App\Services\Statistics\SeasonStatistics;
use Livewire\Livewire;

function statisticsSeason(int $year): Season
{
    return Season::create(['name' => "Noël {$year}", 'start_date' => "{$year}-10-01", 'end_date' => "{$year}-12-20"]);
}

function statisticsFamily(string $city = 'Lausanne'): Family
{
    return Family::create([
        'email' => fake()->unique()->safeEmail(),
        'first_name' => 'Paul',
        'last_name' => 'Martin',
        'street_name' => 'Rue Centrale',
        'house_no' => '8',
        'postal_code' => '1000',
        'city' => $city,
        'phone' => '0791234567',
    ]);
}

/**
 * @param  array<int, array<string, mixed>>  $children
 */
function statisticsRequest(Season $season, Family $family, array $children = [[]]): void
{
    $request = GiftRequest::create(['family_id' => $family->id, 'season_id' => $season->id, 'status' => GiftRequest::STATUS_VALIDATED]);

    foreach ($children as $child) {
        Child::create([
            'gift_request_id' => $request->id,
            'first_name' => 'Alice',
            'gender' => Child::GENDER_GIRL,
            'birth_year' => $season->start_date->year - 7,
            'gift' => 'Poupée',
            'status' => Child::STATUS_VALIDATED,
            ...$child,
        ]);
    }
}

function statisticsReport(): array
{
    return app(SeasonStatistics::class)->report();
}

function statisticsUser(string $role): User
{
    Role::firstOrCreate(['name' => $role]);
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

test('only the seasons from 2026 with requests are counted', function () {
    $family = statisticsFamily();
    statisticsRequest(statisticsSeason(2025), $family);
    statisticsRequest(statisticsSeason(2026), $family);
    statisticsSeason(2027);

    $seasons = statisticsReport()['seasons'];

    expect(array_column($seasons, 'name'))->toBe(['Noël 2026'])
        // The imported seasons are not used to recognize the families either
        ->and($seasons[0]['returningFamilies'])->toBeNull();
});

test('families, children, new and returning families are counted by season', function () {
    [$first, $second] = [statisticsSeason(2026), statisticsSeason(2027)];
    $returning = statisticsFamily();
    statisticsRequest($first, $returning, [[], []]);
    statisticsRequest($first, statisticsFamily());
    statisticsRequest($second, $returning, [['status' => Child::STATUS_GIVEN], ['status' => Child::STATUS_REJECTED]]);
    statisticsRequest($second, statisticsFamily(), [['status' => Child::STATUS_REJECTED_FINAL]]);
    statisticsRequest($second, statisticsFamily(), []);

    [$a, $b] = statisticsReport()['seasons'];

    expect($a)->toMatchArray(['families' => 2, 'children' => 3, 'childrenPerFamily' => 1.5, 'newFamilies' => null])
        ->and($b)->toMatchArray(['families' => 3, 'children' => 3, 'newFamilies' => 2, 'returningFamilies' => 1, 'refused' => 2, 'given' => 1]);
});

test('a returning family is recognized even when its first season is no longer shown', function () {
    $family = statisticsFamily();
    $lastYear = 2026 + SeasonStatistics::MAX_SEASONS;
    statisticsRequest(statisticsSeason(2026), $family);

    foreach (range(2027, $lastYear) as $year) {
        statisticsRequest(statisticsSeason($year), $year === $lastYear ? $family : statisticsFamily());
    }

    $seasons = statisticsReport()['seasons'];

    expect($seasons)->toHaveCount(SeasonStatistics::MAX_SEASONS)
        ->and($seasons[0]['name'])->toBe('Noël 2027')
        ->and($seasons[0]['color'])->toBe(2)
        ->and(end($seasons)['returningFamilies'])->toBe(1);
});

test('ages are computed for the year of the season and impossible ones set apart', function () {
    statisticsRequest(statisticsSeason(2026), statisticsFamily(), [
        ['birth_year' => 2026], ['birth_year' => 2024], ['birth_year' => 2023], ['birth_year' => 2008], ['birth_year' => 12],
    ]);

    expect(array_column(statisticsReport()['ages']['rows'], 'values', 'label'))->toBe([
        '0 à 2 ans' => [2],
        '3 à 5 ans' => [1],
        '6 à 8 ans' => [0],
        '9 à 11 ans' => [0],
        '12 à 14 ans' => [0],
        '15 ans et plus' => [1],
        'Non renseigné' => [1],
    ]);
});

test('spellings of a town are counted together', function () {
    Setting::setValue(Setting::ALLOWED_CITIES, 'Yverdon-les-Bains,Sainte-Croix');
    $season = statisticsSeason(2026);

    foreach (['Yverdon-les-Bains', 'yverdon', 'Yverdon les bains', 'Saint-Croix', 'Genève', 'geneve'] as $city) {
        statisticsRequest($season, statisticsFamily($city));
    }

    expect(array_column(statisticsReport()['towns']['rows'], 'values', 'label'))
        ->toMatchArray(['Yverdon-les-Bains' => [3], 'Sainte-Croix' => [1]])
        ->toHaveCount(3);
});

test('gifts are grouped the same way in every season and the rest is totalled', function () {
    [$first, $second] = [statisticsSeason(2026), statisticsSeason(2027)];
    statisticsRequest($first, statisticsFamily(), [['gift' => 'Vélo'], ['gift' => 'velo 24"'], ['gift' => '---']]);
    statisticsRequest($second, statisticsFamily(), [['gift' => 'Un vélo'], ['gift' => 'Lego'], ['gift' => 'Légo']]);

    $gifts = statisticsReport()['gifts'];

    expect(array_column($gifts['rows'], 'values', 'label'))->toBe(['Vélo' => [2, 1], 'Lego' => [0, 2]])
        ->and($gifts['others'])->toBe([1, 0]);
});

test('registrations are counted by local day, with the empty days, and not moved by a change', function () {
    $season = statisticsSeason(2026);

    // 22:30 UTC on 01.10 is already 02.10 in Switzerland
    foreach (['2026-10-01 08:00', '2026-10-01 22:30', '2026-10-04 10:00'] as $date) {
        $this->travelTo($date);
        statisticsRequest($season, statisticsFamily());
    }

    $this->travelTo('2026-10-05 10:00');
    GiftRequest::where('season_id', $season->id)->first()->resetToPending();

    $report = app(SeasonStatistics::class)->registrationsByDay($season->id);

    expect($report['days'])->toBe(['01.10', '02.10', '03.10', '04.10', '05.10'])
        ->and($report['values'])->toBe([1, 1, 0, 1, 0])
        ->and($report['titles'][3])->toBe('04.10.2026 : 1 (total : 3)');
});

test('registrations stop at the season end but keep the requests made outside its dates', function () {
    $season = statisticsSeason(2026);
    $this->travelTo('2026-09-29 10:00');
    statisticsRequest($season, statisticsFamily());
    $this->travelTo('2027-03-01 10:00');

    $report = app(SeasonStatistics::class)->registrationsByDay($season->id);

    expect($report['days'][0])->toBe('29.09')
        ->and(end($report['days']))->toBe('20.12')
        ->and(array_sum($report['values']))->toBe(1);
});

test('the season of the registrations can be chosen among the shown ones', function () {
    $imported = statisticsSeason(2025);
    $first = statisticsSeason(2026);
    $second = statisticsSeason(2027);
    foreach ([$imported, $first, $second] as $season) {
        statisticsRequest($season, statisticsFamily());
    }

    Livewire::actingAs(statisticsUser(Role::ADMIN))->test(Statistics::class)
        ->assertSet('registrationSeasonId', $second->id)
        ->set('registrationSeasonId', $first->id)
        ->assertSee('Inscriptions par date — Noël 2026')
        ->set('registrationSeasonId', $imported->id)
        ->assertSet('registrationSeasonId', $second->id);
});

test('the page shows the charts', function () {
    statisticsRequest(statisticsSeason(2026), statisticsFamily(), [['gift' => '<b>Vélo</b>']]);
    statisticsRequest(statisticsSeason(2027), statisticsFamily());

    Livewire::actingAs(statisticsUser(Role::ADMIN))->test(Statistics::class)
        ->assertSee(['Noël 2026', 'Noël 2027', 'Inscriptions par date — Noël 2027', 'Âge des enfants', 'Familles par commune', 'Cadeaux les plus demandés'])
        ->assertDontSeeHtml('<b>Vélo</b>')
        ->assertDontSeeHtml('style=');
});

test('the page works without any season or children', function () {
    $user = statisticsUser(Role::ADMIN);
    Livewire::actingAs($user)->test(Statistics::class)->assertSee('Aucune demande depuis 2026');

    statisticsRequest(statisticsSeason(2026), statisticsFamily(), []);
    Livewire::actingAs($user)->test(Statistics::class)->assertSee('Noël 2026')->assertDontSee('Nouvelles familles et familles');
});

test('only admins open the page', function (string $role, int $status) {
    $this->actingAsVerified(statisticsUser($role))->get(route('admin.statistics'))->assertStatus($status);
})->with([
    [Role::ADMIN, 200],
    [Role::ORGANIZER, 403],
    [Role::VALIDATOR, 403],
    [Role::RECEPTION, 403],
]);
