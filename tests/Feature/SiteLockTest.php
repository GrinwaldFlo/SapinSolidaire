<?php

use App\Livewire\Family\Home;
use App\Mail\AccessLinkMail;
use App\Models\EmailToken;
use App\Models\Role;
use App\Models\Season;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
});

function lockSite(bool $locked = true): void
{
    config(['app.site_locked' => $locked]);
}

function createSeason(int $startInDays, int $endInDays): Season
{
    return Season::create([
        'name' => 'Noël',
        'start_date' => now()->addDays($startInDays),
        'end_date' => now()->addDays($endInDays),
    ]);
}

function signInAdmin(object $test): void
{
    Role::firstOrCreate(['name' => Role::ADMIN]);
    $admin = User::factory()->create();
    $admin->assignRole(Role::ADMIN);
    $test->actingAsVerified($admin);
}

test('every route except the home page, its scripts and the health check is closed', function () {
    lockSite();
    signInAdmin($this);
    $open = [];

    foreach (Route::getRoutes() as $route) {
        $uri = '/'.ltrim((string) preg_replace('/\{[^}]+\}/', 'x', $route->uri()), '/');

        foreach ($route->methods() as $method) {
            $response = $this->call($method, $uri);

            if ($response->getStatusCode() !== 404) {
                $open["{$method} {$uri}"] = $response->headers->get('Location') ?? $response->getStatusCode();
            }
        }
    }

    // Remaining paths: anything else in this list is a hole in the lock
    $unexpected = array_filter(
        $open,
        fn (string $request): bool => preg_match('#^(GET|HEAD) (/|/up|/flux/[^ ]+|/livewire-\w+/livewire[\w.]*\.js(\.map)?|/cadeau/x)$#', $request) !== 1,
        ARRAY_FILTER_USE_KEY,
    );

    expect($unexpected)->toBe([])
        ->and($open)->toHaveKey('GET /')
        ->and($open)->toHaveKey('GET /up')
        ->and($open['GET /cadeau/x'])->toBe(route('home'));
});

test('a valid family link leads to the home page while the site is locked', function () {
    createSeason(-10, 20);
    $token = EmailToken::createForEmail('famille@example.com');
    lockSite();

    $this->get(route('gift.form', ['token' => $token->token]))->assertRedirect(route('home'));
});

test('an action of a page opened before the lock is refused', function () {
    createSeason(-10, 20);
    $html = $this->get(route('home'))->assertOk()->getContent();

    callLivewireAction($this, $html, 'sendLink')->assertOk();

    lockSite();

    callLivewireAction($this, $html, 'sendLink')->assertNotFound();
});

test('the locked home page keeps the usual messages', function () {
    lockSite();
    $this->get(route('home'))->assertOk()->assertSee('À bientôt');

    // The lock wins over an active season
    $active = createSeason(-10, 20);
    $this->get(route('home'))->assertOk()->assertSee('À bientôt')->assertDontSee('Demande de cadeau');
    $active->delete();

    $future = createSeason(30, 60);
    $this->get(route('home'))->assertOk()
        ->assertSee('Bientôt disponible')
        ->assertSee($future->start_date->format('d/m/Y'));
});

test('the site is fully available when it is not locked', function () {
    createSeason(-10, 20);
    signInAdmin($this);
    lockSite(false);

    $this->get(route('home'))->assertOk()->assertSee('Demande de cadeau');
    $this->get(route('admin.families'))->assertOk();
});

test('the lock is off by default and reads the usual values of the .env file', function (?string $value, bool $locked) {
    $previous = $_SERVER['SITE_LOCKED'] ?? null;
    unset($_SERVER['SITE_LOCKED'], $_ENV['SITE_LOCKED']);
    putenv('SITE_LOCKED');

    if ($value !== null) {
        $_SERVER['SITE_LOCKED'] = $value;
    }

    try {
        expect((require config_path('app.php'))['site_locked'])->toBe($locked);
    } finally {
        unset($_SERVER['SITE_LOCKED']);
        if ($previous !== null) {
            $_SERVER['SITE_LOCKED'] = $previous;
        }
    }
})->with([[null, false], ['false', false], ['0', false], ['off', false], ['', false], ['true', true], ['1', true], ['on', true]]);

test('no access link can be requested outside an active season', function (?array $season) {
    if ($season !== null) {
        createSeason(...$season);
    }

    Livewire::test(Home::class)->set('email', 'famille@example.com')->call('sendLink')->assertSet('emailSent', false);

    Mail::assertNothingQueued();
    expect(EmailToken::count())->toBe(0);
})->with(['no season' => [null], 'future season' => [[10, 40]], 'past season' => [[-40, -10]]]);

test('an access link can no longer be requested from a page left open after the end of the season', function () {
    $season = createSeason(-10, 20);
    $page = Livewire::test(Home::class)->set('email', 'famille@example.com');

    $season->update(['end_date' => now()->subDay()]);
    $page->call('sendLink')->assertSet('emailSent', false);
    Mail::assertNothingQueued();

    $season->update(['end_date' => now()->addDay()]);
    $page->call('sendLink')->assertSet('emailSent', true);
    Mail::assertQueued(AccessLinkMail::class, 1);
});
