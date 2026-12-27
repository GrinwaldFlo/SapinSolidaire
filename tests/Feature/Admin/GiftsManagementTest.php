<?php

use App\Livewire\Admin\GiftsManagement;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    Setting::clearCache();

    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);
});

test('gifts management page loads configured values', function () {
    Setting::setValue(Setting::GIFT_SUGGESTIONS, "Livre\nJeu");
    Setting::setValue(Setting::GIFT_RESTRICTIONS, 'arme');
    Setting::setValue(Setting::GIFTS_WITH_SHOE_SIZE, 'basket');
    Setting::setValue(Setting::GIFTS_WITH_SIZE, 'veste');
    Setting::setValue(Setting::LARGE_GIFTS, 'vélo');

    $this->actingAsVerified($this->admin);

    Livewire::test(GiftsManagement::class)
        ->assertSet('giftSuggestions', "Livre\nJeu")
        ->assertSet('giftRestrictions', 'arme')
        ->assertSet('giftsWithShoeSize', 'basket')
        ->assertSet('giftsWithSize', 'veste')
        ->assertSet('largeGifts', 'vélo');
});

test('admin can save gifts management settings', function () {
    $this->actingAsVerified($this->admin);

    Livewire::test(GiftsManagement::class)
        ->set('giftSuggestions', "Livre\nPeluche")
        ->set('giftRestrictions', "arme\ncouteau")
        ->set('giftsWithShoeSize', "basket\npatin")
        ->set('giftsWithSize', "veste\npantalon")
        ->set('largeGifts', "vélo\ntrottinette")
        ->call('save')
        ->assertHasNoErrors()
        ->assertSessionHas('message', 'Paramètres cadeaux enregistrés avec succès.')
        ->assertRedirect(route('admin.dashboard'));

    Setting::clearCache();

    expect(Setting::getGiftSuggestions())->toBe(['Livre', 'Peluche']);
    expect(Setting::getGiftRestrictions())->toBe(['arme', 'couteau']);
    expect(Setting::getGiftsWithShoeSize())->toBe(['basket', 'patin']);
    expect(Setting::getGiftsWithSize())->toBe(['veste', 'pantalon']);
    expect(Setting::getLargeGifts())->toBe(['vélo', 'trottinette']);
});

test('gifts management page explains how keyword matching works', function () {
    $this->actingAsVerified($this->admin)
        ->get(route('admin.gifts-management'))
        ->assertOk()
        ->assertSee('Comment fonctionne la recherche des mots-clés ?')
        ->assertSee('Les accents et les majuscules sont ignorés')
        ->assertSee('Gros cadeaux');
});

test('large gifts setting ignores blank lines and surrounding spaces', function () {
    $this->actingAsVerified($this->admin);

    Livewire::test(GiftsManagement::class)
        ->set('largeGifts', "  vélo \n\n trottinette\r\n   \n")
        ->call('save')
        ->assertHasNoErrors();

    Setting::clearCache();

    expect(Setting::getLargeGifts())->toBe(['vélo', 'trottinette']);
});
