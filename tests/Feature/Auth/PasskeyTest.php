<?php

use App\Models\User;
use Tests\Support\FakeAuthenticator;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->authenticator = new FakeAuthenticator(config('app.url'));
});

/**
 * Add a passkey to the account through the routes used by the settings page, then log out.
 */
function registerPasskey(User $user, FakeAuthenticator $authenticator, string $name = 'Téléphone'): void
{
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

    $options = test()->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    test()->postJson(route('passkey.store'), ['name' => $name, 'credential' => $authenticator->register($options)])->assertSuccessful();

    test()->flushSession();
    auth()->logout();
}

function passkeyLoginOptions(): array
{
    return test()->getJson(route('passkey.login-options'))->assertOk()->json('options');
}

test('a user adds a passkey, then logs in with it', function () {
    registerPasskey($this->user, $this->authenticator);
    $this->assertGuest();

    $this->postJson(route('passkey.login'), ['credential' => $this->authenticator->verify(passkeyLoginOptions())])
        ->assertOk()
        ->assertJson(['redirect' => url('/dashboard')]);

    $this->assertAuthenticatedAs($this->user);
    expect($this->user->passkeys()->sole())
        ->name->toBe('Téléphone')
        ->last_used_at->not->toBeNull();
});

test('a passkey login cannot be replayed', function () {
    registerPasskey($this->user, $this->authenticator);
    $credential = $this->authenticator->verify(passkeyLoginOptions());

    $this->postJson(route('passkey.login'), ['credential' => $credential])->assertOk();
    auth()->logout();
    passkeyLoginOptions();

    $this->postJson(route('passkey.login'), ['credential' => $credential])->assertUnprocessable();
    $this->assertGuest();
});

test('an unknown passkey is refused', function () {
    registerPasskey($this->user, $this->authenticator);
    $other = new FakeAuthenticator(config('app.url'));

    $this->postJson(route('passkey.login'), ['credential' => $other->verify(passkeyLoginOptions())])->assertUnprocessable();
    $this->assertGuest();
});

test('a passkey answer given to another site is refused', function () {
    $phishing = new FakeAuthenticator('https://phishing.example');
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $options = $this->getJson(route('passkey.registration-options'))->json('options');

    $this->postJson(route('passkey.store'), ['name' => 'X', 'credential' => $phishing->register($options)])->assertUnprocessable();
    expect($this->user->passkeys()->count())->toBe(0);
});

test('a device that does not check the PIN or the biometrics is refused', function () {
    $tapOnly = new FakeAuthenticator(config('app.url'), verifiesUser: false);
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()]);
    $options = $this->getJson(route('passkey.registration-options'))->json('options');

    $this->postJson(route('passkey.store'), ['name' => 'X', 'credential' => $tapOnly->register($options)])->assertUnprocessable();
    expect($this->user->passkeys()->count())->toBe(0);
});

test('managing passkeys needs a login and a recent password confirmation', function () {
    registerPasskey($this->user, $this->authenticator);
    $passkey = $this->user->passkeys()->sole();

    $this->getJson(route('passkey.registration-options'))->assertUnauthorized();
    $this->delete(route('passkey.destroy', $passkey))->assertRedirect(route('login'));

    $this->actingAs($this->user);
    $this->get(route('passkeys.show'))->assertRedirect(route('password.confirm'));
    $this->getJson(route('passkey.registration-options'))->assertStatus(423);
    $this->delete(route('passkey.destroy', $passkey))->assertRedirect(route('password.confirm'));

    expect($passkey->fresh())->not->toBeNull();
});

test('a user removes a passkey, which can no longer log in', function () {
    registerPasskey($this->user, $this->authenticator);

    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])
        ->from(route('passkeys.show'))
        ->delete(route('passkey.destroy', $this->user->passkeys()->sole()))
        ->assertRedirect(route('passkeys.show'));
    auth()->logout();

    $this->postJson(route('passkey.login'), ['credential' => $this->authenticator->verify(passkeyLoginOptions())])->assertUnprocessable();
    $this->assertGuest();
});

test('a user neither sees nor removes the passkeys of another user', function () {
    registerPasskey($this->user, $this->authenticator, 'Clé de Paul');
    $passkey = $this->user->passkeys()->sole();

    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()]);

    $this->get(route('passkeys.show'))->assertOk()->assertDontSee('Clé de Paul');
    $this->delete(route('passkey.destroy', $passkey))->assertForbidden();
    expect($passkey->fresh())->not->toBeNull();
});

test('the settings page lists the passkeys and the login page offers them', function () {
    registerPasskey($this->user, $this->authenticator);

    $this->get(route('login'))->assertOk()->assertSee('passkey-login-button', false);
    $this->actingAs($this->user)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('passkeys.show'))->assertOk()->assertSee('Téléphone');
});

test('passkey requests are limited by IP, even without session cookie', function () {
    foreach (range(1, 30) as $attempt) {
        $this->getJson(route('passkey.login-options'))->assertOk();
    }

    $this->getJson(route('passkey.login-options'))->assertTooManyRequests();
});
