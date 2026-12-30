<?php

use App\Mail\UserInvitationMail;
use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\SecondFactor;
use App\Services\TrustedDevices;
use App\Services\UserInvitationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Livewire\Features\SupportFileUploads\GenerateSignedUploadUrl;
use Tests\Support\FakeAuthenticator;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->authenticator = new FakeAuthenticator(config('app.url'));
});

function staff(string $role, bool $withTwoFactor = false): User
{
    $user = $withTwoFactor ? User::factory()->withTwoFactor()->create() : User::factory()->create();
    $user->assignRole($role);

    return $user;
}

function addPasskey(User $user, FakeAuthenticator $authenticator): void
{
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $options = test()->getJson(route('passkey.registration-options'))->assertOk()->json('options');
    test()->postJson(route('passkey.store'), ['name' => 'Clé', 'credential' => $authenticator->register($options)])->assertSuccessful();
}

function newSession(): void
{
    test()->flushSession();
    auth()->logout();
}

function passwordLogin(User $user): TestResponse
{
    return test()->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
}

test('admins and organizers without second factor are sent to the setup page', function (string $role) {
    passwordLogin($user = staff($role));
    $this->assertAuthenticatedAs($user);

    foreach (['dashboard', 'admin.dashboard', 'admin.families', 'profile.edit', 'user-password.edit'] as $page) {
        $this->get(route($page))->assertRedirect(route('second-factor.setup'));
    }

    $this->get(route('second-factor.setup'))->assertOk()
        ->assertSee(route('passkeys.show'))
        ->assertSee(route('two-factor.show'));
})->with(Role::SECOND_FACTOR_ROLES);

test('the other roles keep logging in with a password only', function (string $role, string $page) {
    passwordLogin(staff($role));

    $this->get(route($page))->assertOk();
})->with([[Role::VALIDATOR, 'admin.validation'], [Role::FAMILY_VALIDATOR, 'admin.family-validation'], [Role::RECEPTION, 'admin.reception']]);

test('adding a passkey opens the site at once', function () {
    $admin = staff(Role::ADMIN);
    $this->actingAs($admin)->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('passkeys.show'))->assertOk();

    addPasskey($admin, $this->authenticator);

    $this->get(route('admin.users'))->assertOk();
});

test('the 2FA page is open to an admin without second factor', function () {
    $this->actingAs(staff(Role::ADMIN))->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('two-factor.show'))->assertOk();
});

test('a passkey login opens the site', function () {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);
    newSession();

    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $this->authenticator->verify($options)])->assertOk();

    $this->get(route('admin.users'))->assertOk();
});

/**
 * Log in with the passkey, then come back once the session has ended: only the cookies are left.
 */
function passkeyLoginThenNewSession(FakeAuthenticator $authenticator, bool $remember): void
{
    $options = test()->getJson(route('passkey.login-options'))->json('options');
    $response = test()->postJson(route('passkey.login'), ['credential' => $authenticator->verify($options), 'remember' => $remember])->assertOk();
    test()->flushSession();
    Auth::forgetGuards();

    foreach ($response->headers->getCookies() as $cookie) {
        if (str_starts_with($cookie->getName(), 'trusted_device_') || str_starts_with($cookie->getName(), 'remember_web_')) {
            test()->withCookie($cookie->getName(), $response->getCookie($cookie->getName())->getValue());
        }
    }
}

test('after a passkey login with "remember me", the passkey is not asked again until the trust expires', function () {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);
    newSession();
    passkeyLoginThenNewSession($this->authenticator, remember: true);

    $this->travel(TrustedDevice::VALIDITY_DAYS - 1)->days();
    $this->get(route('admin.users'))->assertOk();
    $this->assertAuthenticatedAs($admin);

    // Validity restarted by the previous visit
    $this->flushSession();
    Auth::forgetGuards();
    $this->travel(TrustedDevice::VALIDITY_DAYS)->days();
    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
});

test('after a passkey login without "remember me", the login is asked again', function () {
    addPasskey(staff(Role::ADMIN), $this->authenticator);
    newSession();
    passkeyLoginThenNewSession($this->authenticator, remember: false);

    $this->get(route('admin.users'))->assertRedirect(route('login'));
    expect(TrustedDevice::count())->toBe(0);

    // The password alone does not replace the passkey
    passwordLogin(User::sole());
    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
});

test('a passkey confirmed after a password login trusts the browser only with a valid "remember me"', function (bool $remember, bool $loggedOutElsewhere, int $devices) {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);
    newSession();

    $response = $this->post(route('login.store'), ['email' => $admin->email, 'password' => 'password', 'remember' => $remember]);
    $cookieName = Auth::guard()->getRecallerName();

    if ($remember) {
        // JSON requests only send the cookies with credentials
        $this->withCredentials()->withCookie($cookieName, $response->getCookie($cookieName)->getValue());
    }

    if ($loggedOutElsewhere) {
        $admin->fresh()->forceFill(['remember_token' => 'other'])->save();
        Auth::forgetGuards();
    }

    $options = $this->getJson(route('passkey.confirm-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.confirm'), ['credential' => $this->authenticator->verify($options)])->assertSuccessful();

    $this->get(route('admin.users'))->assertOk();
    expect(TrustedDevice::count())->toBe($devices);
})->with([
    'checked' => [true, false, 1],
    'not checked' => [false, false, 0],
    'cookie no longer valid' => [true, true, 0],
]);

test('removing a passkey forgets the devices only once no second factor is left', function (bool $withTwoFactor, int $devices) {
    app(SecondFactor::class)->markVerified($admin = staff(Role::ADMIN, $withTwoFactor));
    addPasskey($admin, $this->authenticator);
    app(TrustedDevices::class)->trust($admin);
    expect($admin->trustedDevices()->count())->toBe(1);
    $this->get(route('passkeys.show'))->assertOk()->assertSee(__('Trusted devices'));

    $this->delete(route('passkey.destroy', $admin->passkeys()->sole()))->assertRedirect();

    expect($admin->trustedDevices()->count())->toBe($devices);
})->with(['passkey only' => [false, 0], 'with 2FA' => [true, 1]]);

test('a 2FA login opens the site, only once the code is given', function () {
    $admin = staff(Role::ADMIN, withTwoFactor: true);

    passwordLogin($admin)->assertRedirect(route('two-factor.login'));
    $this->get(route('admin.users'))->assertRedirect(route('login'));

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);
    $this->get(route('admin.users'))->assertOk();
});

test('the password alone of an account with a passkey gives access to nothing, not even to another passkey', function () {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);
    newSession();
    passwordLogin($admin);
    $this->assertAuthenticatedAs($admin);
    $this->withSession(['auth.password_confirmed_at' => time()]);

    foreach (Route::getRoutes()->getRoutesByName() as $name => $route) {
        $allowed = ['home', 'logout', 'second-factor.challenge', 'second-factor.code', 'passkey.confirm-options', 'passkey.confirm'];

        // Family form with its uploads (signed URLs), scripts and Livewire updates (checked with the route of the page, see below)
        if (in_array($name, [...$allowed, 'gift.form', 'livewire.upload-file', 'livewire.preview-file'], true) || str_ends_with($name, 'livewire.update')
            || ! in_array('web', $route->gatherMiddleware(), true)) {
            continue;
        }

        $uri = '/'.preg_replace('/\{[^}]+\}/', 'x', $route->uri());
        $response = $this->call($route->methods()[0], $uri);

        // Unknown record of the test address (x): nothing is served either
        expect($response->isRedirect() || in_array($response->getStatusCode(), [403, 404], true))
            ->toBeTrue("{$name} answers {$response->getStatusCode()}");
    }

    $this->getJson(route('passkey.registration-options'))->assertForbidden();
    $this->get(route('two-factor.show'))->assertRedirect(route('second-factor.challenge'));
    expect($admin->passkeys()->count())->toBe(1)->and($admin->fresh()->two_factor_secret)->toBeNull();
});

test('after a password login, the passkey is asked and gives access to the requested page', function () {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);
    newSession();
    passwordLogin($admin);

    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
    $this->get(route('second-factor.challenge'))->assertOk()->assertSee('challenge-passkey-button', false)->assertDontSee('challenge-code-button', false);

    $options = $this->getJson(route('passkey.confirm-options'))->assertOk()->json('options');
    $this->postJson(route('passkey.confirm'), ['credential' => $this->authenticator->verify($options)])
        ->assertOk()->assertJson(['redirect' => route('admin.users')]);

    $this->get(route('admin.users'))->assertOk();
});

test('a session restored without code ("remember me") has to give it', function () {
    $admin = staff(Role::ADMIN, withTwoFactor: true);
    $this->actingAs($admin);

    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
    $this->post(route('second-factor.code'))->assertRedirect(route('two-factor.login'));
    $this->assertGuest();

    $this->get(route('two-factor.login'))->assertOk();
    $this->post(route('two-factor.login.store'), ['recovery_code' => 'wrong']);
    $this->assertGuest();

    $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);
    $this->get(route('admin.users'))->assertOk();
});

test('the proof of one user is not valid for another one in the same session', function () {
    $this->actingAsVerified(staff(Role::ADMIN));
    $this->actingAs(staff(Role::ADMIN, withTwoFactor: true));

    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
});

test('removing the last second factor leads back to the setup page', function () {
    addPasskey($admin = staff(Role::ADMIN), $this->authenticator);

    $this->delete(route('passkey.destroy', $admin->passkeys()->sole()));

    $this->get(route('admin.users'))->assertRedirect(route('second-factor.setup'));
});

test('actions of a page already open are refused as soon as the second factor is required', function () {
    $user = staff(Role::FAMILY_VALIDATOR);
    $html = $this->actingAs($user)->get(route('admin.family-validation'))->assertOk()->getContent();
    $user->assignRole(Role::ORGANIZER);

    // Only one action: within one test, Livewire does not check again a second one of the same page
    callLivewireAction($this, $html, 'skip')->assertForbidden();
});

test('an invited organizer has to set it up right after creating the account', function () {
    Mail::fake();
    app(UserInvitationService::class)->invite('new@example.com', [Role::ORGANIZER], staff(Role::ADMIN));
    $url = Mail::queued(UserInvitationMail::class)->last()->invitationUrl;

    $this->followingRedirects()
        ->post($url, ['name' => 'Bob', 'password' => 'password', 'password_confirmation' => 'password'])
        ->assertOk()->assertSee('setup-passkey-link', false);
});

test('the command resets the second factor of a lost device', function () {
    addPasskey($admin = staff(Role::ADMIN, withTwoFactor: false), $this->authenticator);

    $this->artisan('users:reset-second-factor', ['email' => 'unknown@example.com'])->assertFailed();
    $this->artisan('users:reset-second-factor', ['email' => $admin->email])->expectsConfirmation("Supprimer les clés d'accès et la 2FA de {$admin->name} ({$admin->email}) ?", 'no')->assertFailed();
    expect($admin->fresh()->hasSecondFactor())->toBeTrue();

    $this->artisan('users:reset-second-factor', ['email' => $admin->email])->expectsConfirmation("Supprimer les clés d'accès et la 2FA de {$admin->name} ({$admin->email}) ?", 'yes')->assertSuccessful();

    expect($admin->fresh()->hasSecondFactor())->toBeFalse()
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_SECOND_FACTOR_RESET)->count())->toBe(1);
});

function resetSecondFactor(User $user): void
{
    test()->artisan('users:reset-second-factor', ['email' => $user->email])
        ->expectsConfirmation("Supprimer les clés d'accès et la 2FA de {$user->name} ({$user->email}) ?", 'yes')
        ->assertSuccessful();
}

test('the reset closes the sessions already open, whatever the session driver', function () {
    passwordLogin($admin = staff(Role::ADMIN));
    $this->get(route('second-factor.setup'))->assertOk();

    resetSecondFactor($admin);
    auth()->forgetGuards();

    // The setup pages would let the lost device add its own passkey
    $this->get(route('second-factor.setup'))->assertRedirect(route('login'));
    $this->assertGuest();

    // The person logs in again normally
    passwordLogin($admin);
    auth()->forgetGuards();
    $this->get(route('second-factor.setup'))->assertOk();
});

test('the reset refuses the background requests of the lost device', function () {
    passwordLogin($admin = staff(Role::ADMIN));
    resetSecondFactor($admin);
    auth()->forgetGuards();

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->getJson(route('passkey.registration-options'))->assertUnauthorized();
});

test('the reset of a user leaves the sessions of the others open', function () {
    passwordLogin(staff(Role::ADMIN));
    resetSecondFactor(staff(Role::ADMIN));
    auth()->forgetGuards();

    $this->get(route('second-factor.setup'))->assertOk();
});

test('the reset cancels "remember me"', function () {
    $admin = staff(Role::ADMIN);
    $admin->forceFill(['remember_token' => 'token'])->save();

    resetSecondFactor($admin);

    expect($admin->fresh()->remember_token)->toBeNull();
});

test('a proof can be uploaded in the family form without the second factor, with a signed URL only', function () {
    Storage::fake('tmp-for-tests');
    $this->actingAs(staff(Role::ORGANIZER, withTwoFactor: true));

    $this->postJson(route('livewire.upload-file'))->assertUnauthorized();
    $this->post(app(GenerateSignedUploadUrl::class)->forLocal(), ['files' => [UploadedFile::fake()->image('proof.jpg')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonCount(1, 'paths');
});
