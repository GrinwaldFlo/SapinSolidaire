<?php

use App\Mail\Contracts\NotArchived;
use App\Mail\EmailCodeMail;
use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\SentMailLog;
use App\Models\TrustedDevice;
use App\Models\User;
use App\Services\EmailCodes;
use App\Services\UserLoginLog;
use App\Support\BrowserName;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Mail::fake();
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Role::ADMIN);
});

function enableEmailCodes(User $user): void
{
    $user->forceFill(['email_code_confirmed_at' => now()])->save();
}

function logInWithPassword(User $user, array $data = []): TestResponse
{
    return test()->post(route('login.store'), ['email' => $user->email, 'password' => 'password', ...$data]);
}

function lastEmailCode(): string
{
    return Mail::queued(EmailCodeMail::class)->last()->code;
}

function wrongEmailCode(): string
{
    return lastEmailCode() === '000000' ? '111111' : '000000';
}

function submitEmailCode(string $code): TestResponse
{
    return test()->post(route('email-code.store'), ['code' => $code]);
}

/**
 * New session in the same browser: only the trusted device cookie of the given response is kept (as after a logout),
 * and the "remember me" one if asked.
 */
function reopenBrowser(?TestResponse $response = null, bool $loggedOut = true): void
{
    test()->flushSession();
    Auth::forgetGuards();

    foreach ($response?->headers->getCookies() ?? [] as $cookie) {
        if (str_starts_with($cookie->getName(), 'trusted_device_') || (! $loggedOut && str_starts_with($cookie->getName(), 'remember_web_'))) {
            test()->withCookie($cookie->getName(), $response->getCookie($cookie->getName())->getValue());
        }
    }
}

/**
 * Log in with a code and "remember me", then log out: the next login of the browser comes from a trusted device.
 */
function trustThisBrowser(User $user, bool $loggedOut = true): TestResponse
{
    enableEmailCodes($user);
    logInWithPassword($user, ['remember' => 'on']);
    if ($user->hasEnabledTwoFactorAuthentication()) {
        test()->post(route('email-code.send'));
    }
    $response = submitEmailCode(lastEmailCode());
    reopenBrowser($response, $loggedOut);

    return $response;
}

test('an admin without second factor can choose codes by email', function () {
    $this->actingAs($this->admin)->get(route('second-factor.setup'))->assertOk()->assertSee('setup-email-code-link', false);

    $component = Livewire::actingAs($this->admin)->test('pages::settings.two-factor.email-codes')->call('sendCode');
    Mail::assertQueued(EmailCodeMail::class, fn ($mail) => $mail->hasTo($this->admin->email));

    $component->set('code', wrongEmailCode())->call('confirm')->assertHasErrors('code');
    expect($this->admin->fresh()->hasSecondFactor())->toBeFalse();

    $component->set('code', lastEmailCode())->call('confirm')->assertHasNoErrors()->assertSet('enabled', true);
    expect($this->admin->fresh()->hasEmailCodesEnabled())->toBeTrue()
        ->and($this->admin->trustedDevices()->count())->toBe(0);

    $this->get(route('admin.users'))->assertOk();
});

test('the login asks for the code and opens the site', function () {
    enableEmailCodes($this->admin);

    logInWithPassword($this->admin)->assertRedirect(route('email-code.show'));
    $this->assertGuest();
    $this->get(route('email-code.show'))->assertOk()->assertSee($this->admin->email);
    $this->get(route('admin.users'))->assertRedirect(route('login'));

    submitEmailCode(wrongEmailCode())->assertRedirect(route('email-code.show'))->assertSessionHasErrors('code');
    $this->assertGuest();

    submitEmailCode(' '.substr(lastEmailCode(), 0, 3).' '.substr(lastEmailCode(), 3))->assertRedirect();
    $this->assertAuthenticatedAs($this->admin);
    $this->get(route('admin.users'))->assertOk();

    expect(AdminActionLog::where('action_type', AdminActionLog::ACTION_USER_LOGIN)->sole()->description)
        ->toContain(UserLoginLog::METHOD_EMAIL_CODE);
});

test('the code pages are closed before the password is accepted', function () {
    enableEmailCodes($this->admin);

    $this->get(route('email-code.show'))->assertRedirect(route('login'));
    $this->post(route('email-code.send'))->assertRedirect(route('login'));
    submitEmailCode('123456')->assertRedirect(route('login'));
    Mail::assertNothingQueued();
});

test('an account with only an authenticator app cannot get a code by email', function () {
    $user = User::factory()->withTwoFactor()->create();
    logInWithPassword($user)->assertRedirect(route('two-factor.login'));

    $this->get(route('two-factor.login'))->assertOk()->assertDontSee('receive-email-code-button', false);
    $this->post(route('email-code.send'))->assertRedirect(route('login'));
    Mail::assertNothingQueued();
});

test('an account with both methods can choose the email', function () {
    $user = User::factory()->withTwoFactor()->create();
    enableEmailCodes($user);
    logInWithPassword($user)->assertRedirect(route('two-factor.login'));
    Mail::assertNothingQueued();

    $this->get(route('two-factor.login'))->assertSee('receive-email-code-button', false);
    $this->post(route('email-code.send'))->assertRedirect(route('email-code.show'));
    submitEmailCode(lastEmailCode());
    $this->assertAuthenticatedAs($user);
});

test('a code expires', function () {
    enableEmailCodes($this->admin);
    logInWithPassword($this->admin);

    $this->travel(EmailCodes::VALIDITY_MINUTES)->minutes();
    submitEmailCode(lastEmailCode())->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('a code works only once', function () {
    $this->actingAs($this->admin);
    $codes = app(EmailCodes::class);
    $codes->send($this->admin);

    expect($codes->verify(User::factory()->create(), lastEmailCode()))->toBeFalse()
        ->and($codes->verify($this->admin, lastEmailCode()))->toBeTrue()
        ->and($codes->verify($this->admin, lastEmailCode()))->toBeFalse();
});

test('a new code replaces the former one', function () {
    $codes = app(EmailCodes::class);
    $codes->send($this->admin);
    $former = lastEmailCode();
    do {
        $codes->send($this->admin);
    } while (lastEmailCode() === $former);

    expect($codes->verify($this->admin, $former))->toBeFalse()
        ->and($codes->verify($this->admin, lastEmailCode()))->toBeTrue();
});

test('after too many wrong codes, even the right one is refused until a new code is sent', function () {
    enableEmailCodes($this->admin);
    logInWithPassword($this->admin);

    foreach (range(1, EmailCodes::MAX_ATTEMPTS) as $attempt) {
        submitEmailCode(wrongEmailCode());
    }
    submitEmailCode(lastEmailCode())->assertSessionHasErrors('code');
    $this->assertGuest();

    $this->post(route('email-code.send'));
    submitEmailCode(lastEmailCode());
    $this->assertAuthenticatedAs($this->admin);
});

test('the number of codes sent is limited per user', function () {
    enableEmailCodes($this->admin);
    logInWithPassword($this->admin);
    foreach (range(2, EmailCodes::MAX_SENDS) as $send) {
        $this->post(route('email-code.send'))->assertSessionHasNoErrors();
    }

    $this->post(route('email-code.send'))->assertSessionHasErrors('code');
    Mail::assertQueued(EmailCodeMail::class, EmailCodes::MAX_SENDS);
});

test('the email shows the code, is logged without it and is never readable elsewhere', function () {
    app(EmailCodes::class)->send($this->admin);
    $mail = Mail::queued(EmailCodeMail::class)->sole();

    expect($mail)->toBeInstanceOf(NotArchived::class)->toBeInstanceOf(ShouldBeEncrypted::class);
    $mail->assertSeeInHtml($mail->code)->assertSeeInText($mail->code);
    expect($mail->envelope()->subject)->not->toContain($mail->code)
        ->and(SentMailLog::sole()->toJson())->not->toContain($mail->code)
        ->and(json_encode(session()->all()))->not->toContain('"'.$mail->code.'"');
});

test('a trusted device only asks for the password, and its validity restarts', function () {
    trustThisBrowser($this->admin);
    $this->travel(TrustedDevice::VALIDITY_DAYS - 1)->days();

    $response = logInWithPassword($this->admin);
    $this->assertAuthenticatedAs($this->admin);
    $this->get(route('admin.users'))->assertOk();
    Mail::assertQueued(EmailCodeMail::class, 1);
    expect(AdminActionLog::where('description', 'like', '%'.UserLoginLog::METHOD_TRUSTED_DEVICE.'%')->count())->toBe(1);

    reopenBrowser($response);
    $this->travel(TrustedDevice::VALIDITY_DAYS - 1)->days();
    logInWithPassword($this->admin);
    $this->assertAuthenticatedAs($this->admin);
    expect(TrustedDevice::count())->toBe(1);
});

test('the wrong password is refused on a trusted device', function () {
    trustThisBrowser($this->admin);

    logInWithPassword($this->admin, ['password' => 'wrong'])->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('the code is asked again once the trust has expired', function () {
    trustThisBrowser($this->admin);
    $this->travel(TrustedDevice::VALIDITY_DAYS)->days();

    logInWithPassword($this->admin)->assertRedirect(route('email-code.show'));
    $this->assertGuest();

    $this->artisan('tokens:clean')->assertSuccessful();
    expect(TrustedDevice::count())->toBe(0);
});

test('the code is asked on another browser, and to another user of the same browser', function () {
    trustThisBrowser($this->admin);
    enableEmailCodes($other = User::factory()->create());

    logInWithPassword($other)->assertRedirect(route('email-code.show'));
    $this->assertGuest();

    reopenBrowser();
    $this->defaultCookies = [];
    logInWithPassword($this->admin)->assertRedirect(route('email-code.show'));
    $this->assertGuest();
});

test('a code of the authenticator app also makes the device trusted, only with "remember me"', function (bool $remember) {
    $user = User::factory()->withTwoFactor()->create();
    logInWithPassword($user, ['remember' => $remember]);
    $response = $this->post(route('two-factor.login.store'), ['recovery_code' => 'recovery-code-1']);
    $this->assertAuthenticatedAs($user);
    reopenBrowser($response);

    logInWithPassword($user);
    $remember ? $this->assertAuthenticatedAs($user) : $this->assertGuest();
    expect(TrustedDevice::count())->toBe($remember ? 1 : 0);
})->with(['checked' => true, 'not checked' => false]);

test('a former "remember me" cookie does not make the device trusted when a code confirms the session', function () {
    enableEmailCodes($this->admin);
    $this->admin->forceFill(['remember_token' => 'current'])->save();
    $this->actingAs($this->admin)
        ->withCookie(Auth::guard()->getRecallerName(), $this->admin->id.'|former|'.$this->admin->password)
        ->post(route('second-factor.code'), ['method' => 'email'])->assertRedirect(route('email-code.show'));

    submitEmailCode(lastEmailCode());
    $this->assertAuthenticatedAs($this->admin);
    expect(TrustedDevice::count())->toBe(0);
});

test('"remember me" opens the site directly on a trusted device only', function () {
    $response = trustThisBrowser($this->admin, loggedOut: false);
    $this->get(route('admin.users'))->assertOk();

    reopenBrowser($response, loggedOut: false);
    TrustedDevice::query()->delete();
    $this->get(route('admin.users'))->assertRedirect(route('second-factor.challenge'));
    $this->get(route('second-factor.challenge'))->assertOk()->assertSee('challenge-email-code-button', false);

    $this->post(route('second-factor.code'), ['method' => 'email'])->assertRedirect(route('email-code.show'));
    $this->assertGuest();
    submitEmailCode(lastEmailCode())->assertRedirect(route('admin.users'));
    $this->get(route('admin.users'))->assertOk();
    // "Remember me" was still valid: trusted again
    expect(TrustedDevice::count())->toBe(1);
});

test('without "remember me", the code is asked again at the next login', function () {
    enableEmailCodes($this->admin);
    logInWithPassword($this->admin);
    $response = submitEmailCode(lastEmailCode());
    $this->assertAuthenticatedAs($this->admin);
    expect(TrustedDevice::count())->toBe(0);

    reopenBrowser($response);
    logInWithPassword($this->admin)->assertRedirect(route('email-code.show'));
    $this->assertGuest();
});

test('changing the password forgets the devices', function () {
    trustThisBrowser($this->admin);

    Livewire::actingAs($this->admin)->test('pages::settings.password')
        ->set('current_password', 'password')->set('password', 'new-password')->set('password_confirmation', 'new-password')
        ->call('updatePassword')->assertHasNoErrors();

    expect(TrustedDevice::count())->toBe(0);
});

test('resetting the password forgets the devices', function () {
    trustThisBrowser($this->admin);

    $this->post(route('password.update'), [
        'token' => Password::createToken($this->admin), 'email' => $this->admin->email,
        'password' => 'new-password', 'password_confirmation' => 'new-password',
    ])->assertSessionHasNoErrors();

    expect(TrustedDevice::count())->toBe(0);
});

test('the reset command removes the codes by email and the devices', function () {
    trustThisBrowser($this->admin);

    $this->artisan('users:reset-second-factor', ['email' => $this->admin->email])
        ->expectsConfirmation("Supprimer les clés d'accès et la 2FA de {$this->admin->name} ({$this->admin->email}) ?", 'yes')
        ->assertSuccessful();

    expect($this->admin->fresh()->hasSecondFactor())->toBeFalse()->and(TrustedDevice::count())->toBe(0);
});

test('the devices are forgotten only once no second factor is left', function () {
    $user = User::factory()->withTwoFactor()->create();
    trustThisBrowser($user);
    $this->actingAs($user = $user->fresh());

    Livewire::test('pages::settings.two-factor')->call('disable');
    expect($user->trustedDevices()->count())->toBe(1);

    Livewire::test('pages::settings.two-factor.email-codes')->call('disable')->assertSet('enabled', false);
    expect($user->trustedDevices()->count())->toBe(0);
});

test('a user sees and forgets only the own devices', function () {
    trustThisBrowser($this->admin);
    $device = $this->admin->trustedDevices()->sole();

    Livewire::actingAs(User::factory()->create())->test('pages::settings.two-factor.trusted-devices')
        ->assertDontSee($device->name)->call('forget', $device->id);
    expect(TrustedDevice::count())->toBe(1);

    Livewire::actingAs($this->admin)->test('pages::settings.two-factor.trusted-devices')
        ->assertSee($device->name)->call('forget', $device->id)->assertDontSee($device->name);
    expect(TrustedDevice::count())->toBe(0);
});

test('the cookie holds a token that is not stored, unreadable by scripts', function () {
    $response = trustThisBrowser($this->admin);
    $name = collect($response->headers->getCookies())->first(fn ($cookie) => str_starts_with($cookie->getName(), 'trusted_device_'))->getName();
    $cookie = $response->getCookie($name);

    expect($cookie->isHttpOnly())->toBeTrue()
        ->and(TrustedDevice::sole()->token_hash)->not->toBe($cookie->getValue())->toBe(TrustedDevice::hashToken($cookie->getValue()));
});

test('browsers get a readable name', function (?string $userAgent, string $name) {
    expect(BrowserName::fromUserAgent($userAgent))->toBe($name);
})->with([
    ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Safari/537.36 Edg/140.0', 'Edge (Windows)'],
    ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0 Mobile Safari/537.36', 'Chrome (Android)'],
    ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1 (KHTML, like Gecko) Version/18.0 Mobile Safari/604.1', 'Safari (iPhone)'],
    ['Mozilla/5.0 (X11; Linux x86_64; rv:140.0) Gecko/20100101 Firefox/140.0', 'Firefox (Linux)'],
    [null, 'Navigateur inconnu'],
]);
