<?php

use App\Services\Statistics\GiftGrouper;

/**
 * @param  array<string, int>  $gifts
 * @return array<string, array<int, string>> label => gift texts
 */
function groupedGifts(array $gifts): array
{
    return array_column((new GiftGrouper)->group($gifts), 'gifts', 'label');
}

test('accents, case, plural, articles and sizes do not separate gifts', function () {
    expect(groupedGifts(['Vélo' => 5, 'velo 24"' => 2, 'Un très grand VÉLO' => 1, 'des vélos' => 1]))
        ->toBe(['Vélo' => ['Vélo', 'velo 24"', 'Un très grand VÉLO', 'des vélos']]);
});

test('typing errors join the usual spelling', function () {
    expect(groupedGifts(['Trotinette' => 1, 'Trottinette' => 6]))->toBe(['Trottinette' => ['Trottinette', 'Trotinette']]);
});

test('variants of a gift are one group named after the gift', function () {
    expect(groupedGifts(['voiture téléguidée' => 2, 'Voiture Bugatti' => 2, 'Petites voitures' => 1]))
        ->toHaveKey('Voiture')->toHaveCount(1);
});

test('general words are completed with the next one', function () {
    expect(groupedGifts(['Kit de couture' => 3, 'Kit de peinture' => 2, 'jeu de société' => 1, 'Jeux de societe' => 1, 'Jeu' => 1]))
        ->toHaveKeys(['Kit de couture', 'Kit de peinture', 'Jeu'])->toHaveCount(4);
});

test('the age or gender of the child does not name a gift', function () {
    expect(groupedGifts(['Jouet' => 3, 'Jouet fille 9 ans' => 1, 'jouet pour enfant' => 1]))->toHaveCount(1);
});

test('different gifts stay apart', function () {
    expect(groupedGifts(['Ballon de foot' => 1, 'Avion' => 1, 'Robot' => 1, 'Robe' => 1]))->toHaveCount(4);
});

test('the most used text names the group and hyphenated words are kept', function () {
    expect(array_keys(groupedGifts(['Pâte à modeler' => 4, 'Pâte à modeler naturelle' => 1, 'Cerf-volant' => 2])))
        ->toBe(['Pâte à modeler', 'Cerf-volant']);
});

test('texts without any meaningful word are left out', function () {
    expect(groupedGifts(['' => 2, '-----' => 1, '24' => 1, 'de la' => 1]))->toBe([]);
});
