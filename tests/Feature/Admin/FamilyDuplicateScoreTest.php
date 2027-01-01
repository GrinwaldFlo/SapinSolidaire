<?php

use App\Models\Child;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Services\FamilyDuplicateService;

function scoredFamily(string $email, array $attributes = []): Family
{
    return Family::create([
        'email' => $email,
        'first_name' => 'Paul',
        'last_name' => 'Martin',
        'street_name' => 'Rue Centrale',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '+41791234567',
        ...$attributes,
    ]);
}

/**
 * @param  array<string, int>  $children  Birth year by first name
 */
function registerScoredChildren(Family $family, int $year, array $children): void
{
    $season = Season::firstOrCreate(
        ['name' => "Noël {$year}"],
        ['start_date' => "{$year}-10-01", 'end_date' => "{$year}-12-31"],
    );
    $request = GiftRequest::create([
        'family_id' => $family->id,
        'season_id' => $season->id,
        'status' => GiftRequest::STATUS_PENDING,
    ]);

    foreach ($children as $firstName => $birthYear) {
        Child::create([
            'gift_request_id' => $request->id,
            'first_name' => $firstName,
            'gender' => Child::GENDER_UNSPECIFIED,
            'birth_year' => $birthYear,
            'gift' => 'Livre',
            'status' => Child::STATUS_PENDING,
        ]);
    }
}

beforeEach(function () {
    $this->service = app(FamilyDuplicateService::class);
    $this->familyA = scoredFamily('a@example.com');
    $this->familyB = scoredFamily('b@example.com');
});

it('gives 25 points to the last name and 35 to the children', function () {
    registerScoredChildren($this->familyA, 2025, ['Léa' => 2018]);
    registerScoredChildren($this->familyB, 2025, ['Lea' => 2018]);

    $result = $this->service->score($this->familyA, $this->familyB);

    expect($result['score'])->toBe(100.0)
        ->and($result['details']['last_name'])->toBe(25.0)
        ->and($result['details']['children'])->toBe(35.0);
});

it('lowers the score of identical families with different children', function () {
    registerScoredChildren($this->familyA, 2025, ['Léa' => 2018]);
    registerScoredChildren($this->familyB, 2025, ['Hugo' => 2012]);

    $result = $this->service->score($this->familyA, $this->familyB);

    // 75 points of 110
    expect($result['details']['children'])->toBe(0.0)
        ->and($result['score'])->toBe(68.2);
});

it('counts once a child registered in several seasons', function () {
    registerScoredChildren($this->familyA, 2024, ['Léa' => 2018]);
    registerScoredChildren($this->familyA, 2025, ['LEA ' => 2018]);
    registerScoredChildren($this->familyB, 2025, ['Léa' => 2018]);

    expect($this->service->score($this->familyA, $this->familyB)['details']['children'])->toBe(35.0)
        ->and($this->service->score($this->familyB, $this->familyA)['details']['children'])->toBe(35.0);
});

it('compares the children season by season and keeps the best season', function () {
    registerScoredChildren($this->familyA, 2024, ['Léa' => 2018]);
    registerScoredChildren($this->familyA, 2025, ['Léa' => 2018, 'Hugo' => 2012]);
    registerScoredChildren($this->familyB, 2025, ['Léa' => 2018, 'Hugo' => 2012, 'Zoé' => 2015, 'Max' => 2020]);

    expect($this->service->score($this->familyA, $this->familyB)['details']['children'])->toBe(17.5);
});

it('reports the two parents of the same children despite older seasons written differently', function () {
    $father = scoredFamily('father@example.com', ['first_name' => 'Karim', 'last_name' => 'Perrin', 'phone' => '+41791111111']);
    $mother = scoredFamily('mother@example.com', ['first_name' => 'Ursula', 'last_name' => 'Weber', 'phone' => '+41792222222']);
    registerScoredChildren($father, 2026, ['Amandine' => 2015, 'Rosalie' => 2018, 'Fabrice' => 2020]);
    registerScoredChildren($mother, 2026, ['Amandine' => 2015, 'Rosalie' => 2018, 'Fabrice' => 2020]);
    registerScoredChildren($mother, 2025, ['Fabrice' => 2019, 'Rosalie' => 2017, 'Amandine Perrin' => 2014]);
    registerScoredChildren($mother, 2024, ['Amandine Perrin' => 2024, 'Rosalie perrin' => 2024, 'Fabrice Perrin' => 2020]);

    $result = $this->service->score($father, $mother);

    expect($result['details']['children'])->toBe(35.0)
        ->and($result['score'])->toBeGreaterThanOrEqual(FamilyDuplicateService::DEFAULT_THRESHOLD);
});

it('compares the first names and birth years of the children', function (array $childA, array $childB, float $points) {
    registerScoredChildren($this->familyA, 2025, $childA);
    registerScoredChildren($this->familyB, 2025, $childB);

    expect($this->service->score($this->familyA, $this->familyB)['details']['children'])->toBe($points)
        ->and($this->service->score($this->familyB, $this->familyA)['details']['children'])->toBe($points);
})->with([
    'different names, close birth years' => [['Sayan' => 2023], ['Osman' => 2022], 0.0],
    'different names, same birth year' => [['Mustafa' => 2014], ['Mohammad' => 2014], 0.0],
    'spelling variant' => [['Mohamed' => 2014], ['Mohammed' => 2014], 35.0],
    'last name added' => [['Ema' => 2018], ['Ema Martin' => 2018], 35.0],
    'same name, 2 years apart' => [['Léa' => 2018], ['Léa' => 2016], 35.0],
    'same name, 3 years apart' => [['Léa' => 2018], ['Léa' => 2015], 0.0],
    'remark added' => [['Heran' => 2012], ['Heran (fille)' => 2012], 35.0],
]);
