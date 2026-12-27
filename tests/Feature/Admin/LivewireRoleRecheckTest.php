<?php

use App\Models\Role;
use App\Models\User;

beforeEach(function () {
    Role::firstOrCreate(['name' => Role::FAMILY_VALIDATOR]);
    $this->user = User::factory()->create();
    $this->user->assignRole(Role::FAMILY_VALIDATOR);
});

test('a user keeping the role can run actions on the page', function () {
    $html = $this->actingAs($this->user)->get(route('admin.family-validation'))->assertOk()->getContent();

    callLivewireAction($this, $html, 'skip')->assertOk();
});

test('a user whose role was removed can no longer run actions on an open page', function () {
    $html = $this->actingAs($this->user)->get(route('admin.family-validation'))->assertOk()->getContent();

    $this->user->removeRole(Role::FAMILY_VALIDATOR);

    callLivewireAction($this, $html, 'skip')->assertForbidden();
});
