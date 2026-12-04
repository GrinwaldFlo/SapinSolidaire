<?php

use App\Livewire\Admin\SettingsManagement;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use Livewire\Livewire;

beforeEach(function () {
    Setting::clearCache();
    Setting::setValue(Setting::MAX_CONSECUTIVE_YEARS, 3);

    Role::firstOrCreate(['name' => Role::ADMIN]);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);
    $this->actingAs($this->admin);
});

test('admin can disable the consecutive years limit with 0', function () {
    Livewire::test(SettingsManagement::class)
        ->set('maxConsecutiveYears', 0)
        ->assertSee('Limite désactivée')
        ->call('save')
        ->assertHasNoErrors();

    Setting::clearCache();
    expect(Setting::getMaxConsecutiveYears())->toBe(0)
        ->and(Setting::isConsecutiveYearsLimitEnabled())->toBeFalse();
});

test('the consecutive years limit is enabled by default', function () {
    expect(Setting::isConsecutiveYearsLimitEnabled())->toBeTrue();
});

test('invalid consecutive years values are refused', function (int $value) {
    Livewire::test(SettingsManagement::class)
        ->set('maxConsecutiveYears', $value)
        ->call('save')
        ->assertHasErrors('maxConsecutiveYears');

    Setting::clearCache();
    expect(Setting::getMaxConsecutiveYears())->toBe(3);
})->with([1, -1, 11]);

test('a consecutive years limit between 2 and 10 is accepted', function () {
    Livewire::test(SettingsManagement::class)
        ->set('maxConsecutiveYears', 2)
        ->call('save')
        ->assertHasNoErrors();

    Setting::clearCache();
    expect(Setting::getMaxConsecutiveYears())->toBe(2);
});
