<?php

use App\Models\Family;
use App\Models\Role;
use App\Models\User;
use App\Services\RoleAccessMap;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    Role::firstOrCreate(['name' => Role::ADMIN]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);
    $this->actingAsVerified($this->admin);
});

function useEnvironment(string $environment): void
{
    app()->detectEnvironment(fn (): string => $environment);
}

dataset('development pages', ['admin.dev-tools', 'admin.css-showcase']);

test('development pages do not exist in production, even for an admin', function (string $route) {
    useEnvironment('production');

    $this->get(route($route))->assertNotFound();
})->with('development pages');

test('development pages stay available on the local and test sites', function (string $route, string $environment) {
    useEnvironment($environment);

    $this->get(route($route))->assertOk();
})->with('development pages')->with(['local', 'test']);

test('deleting all the data is refused in production, even from a page already open', function () {
    Family::create(['email' => 'famille@example.com', 'first_name' => 'Alice', 'last_name' => 'Martin']);
    $html = $this->get(route('admin.dev-tools'))->assertOk()->getContent();

    // Outside the "testing" environment the forgery protection is active: same-origin request, as a browser sends
    useEnvironment('production');
    $this->withHeaders(['Sec-Fetch-Site' => 'same-origin']);

    callLivewireAction($this, $html, 'nukeDangerZone')->assertNotFound();
    expect(Family::count())->toBe(1);

    useEnvironment('local');

    callLivewireAction($this, $html, 'nukeDangerZone')->assertOk();
    expect(Family::count())->toBe(0);
});

test('the menu shows the development pages except in production', function () {
    $this->get(route('admin.users'))->assertSee(route('admin.dev-tools'))->assertSee(route('admin.css-showcase'));

    useEnvironment('production');

    $this->get(route('admin.users'))->assertOk()
        ->assertDontSee(route('admin.dev-tools'))
        ->assertDontSee(route('admin.css-showcase'));
});

test('the role access matrix lists the development pages except in production', function () {
    $labels = fn (): array => array_column(app(RoleAccessMap::class)->pages(), 'label');

    expect($labels())->toContain('Dev Tools', 'CSS Showcase');

    useEnvironment('production');

    expect($labels())->not->toContain('Dev Tools')
        ->not->toContain('CSS Showcase')
        ->toContain('Utilisateurs');
});
