<?php

use App\Livewire\Admin\AdminActionLogs;
use App\Livewire\Admin\UserManagement;
use App\Mail\UserInvitationMail;
use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\User;
use App\Services\UserInvitationService;
use App\Services\UserLoginLog;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Support\FakeAuthenticator;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->admin = User::factory()->create(['name' => 'Alice Admin', 'email' => 'alice@example.com']);
    $this->admin->assignRole(Role::ADMIN);
    $this->user = User::factory()->create(['name' => 'Bob', 'email' => 'bob@example.com']);
});

function loginDescriptions(User $user): array
{
    return AdminActionLog::where('action_type', AdminActionLog::ACTION_USER_LOGIN)
        ->where('user_id', $user->id)->where('user_label', $user->name)
        ->orderBy('id')->pluck('description')->all();
}

function givePasskey(User $user): FakeAuthenticator
{
    $authenticator = new FakeAuthenticator(config('app.url'));
    test()->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $options = test()->getJson(route('passkey.registration-options'))->json('options');
    test()->postJson(route('passkey.store'), ['name' => 'Clé', 'credential' => $authenticator->register($options)])->assertSuccessful();
    test()->flushSession();
    Auth::logout();

    return $authenticator;
}

function saveRolesOf(User $user, array $roles)
{
    return Livewire::actingAs(test()->admin)->test(UserManagement::class)
        ->call('editRoles', $user->id)->set('selectedRoles', $roles)->call('saveRoles');
}

test('a password login is recorded once with the IP address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->post(route('login.store'), ['email' => 'bob@example.com', 'password' => 'password']);
    $this->get(route('dashboard'));

    expect(loginDescriptions($this->user))->toBe(['Connexion : mot de passe (IP 203.0.113.7)']);
});

test('a refused login is not recorded as a login', function () {
    $this->post(route('login.store'), ['email' => 'bob@example.com', 'password' => 'wrong']);

    expect(AdminActionLog::count())->toBe(0);
});

test('a 2FA login is recorded only once the code is given', function () {
    $user = User::factory()->withTwoFactor()->create();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
    expect(loginDescriptions($user))->toBe([]);

    $this->post(route('two-factor.login.store'), ['recovery_code' => $user->recoveryCodes()[0]]);

    $this->assertAuthenticatedAs($user);
    expect(loginDescriptions($user))->toBe(['Connexion : '.UserLoginLog::METHOD_CODE.' (IP 127.0.0.1)']);
});

test('a passkey login is recorded as such', function () {
    $authenticator = givePasskey($this->user);
    $options = $this->getJson(route('passkey.login-options'))->json('options');
    $this->postJson(route('passkey.login'), ['credential' => $authenticator->verify($options)])->assertOk();

    expect(loginDescriptions($this->user))->toBe(["Connexion : clé d'accès (IP 127.0.0.1)"]);
});

test('a password login then confirmed with the passkey records both steps', function () {
    $authenticator = givePasskey($this->admin);
    $this->post(route('login.store'), ['email' => 'alice@example.com', 'password' => 'password']);
    expect(loginDescriptions($this->admin))->toBe(['Connexion : mot de passe (IP 127.0.0.1)']);

    $options = $this->getJson(route('passkey.confirm-options'))->json('options');
    $this->postJson(route('passkey.confirm'), ['credential' => $authenticator->verify($options)])->assertSuccessful();

    expect(loginDescriptions($this->admin))->toBe([
        'Connexion : mot de passe (IP 127.0.0.1)',
        "Identité confirmée : clé d'accès (IP 127.0.0.1)",
    ]);
});

test('a session reopened by remember me is recorded', function () {
    $response = $this->post(route('login.store'), ['email' => 'bob@example.com', 'password' => 'password', 'remember' => 'on']);
    $cookie = $response->getCookie(Auth::guard('web')->getRecallerName());
    AdminActionLog::query()->delete();
    $this->flushSession();
    Auth::forgetGuards();

    $this->withCookie($cookie->getName(), $cookie->getValue())->get(route('dashboard'))->assertOk();

    expect(loginDescriptions($this->user))->toBe(['Connexion : '.UserLoginLog::METHOD_REMEMBER.' (IP 127.0.0.1)']);
});

test('the first login from an invitation is recorded', function () {
    Mail::fake();
    app(UserInvitationService::class)->invite('new@example.com', [Role::RECEPTION], $this->admin);
    $url = Mail::queued(UserInvitationMail::class)->first()->invitationUrl;

    $this->post($url, ['name' => 'Nina', 'password' => 'Un-mot-de-passe-1!', 'password_confirmation' => 'Un-mot-de-passe-1!']);

    expect(loginDescriptions(User::where('email', 'new@example.com')->sole()))
        ->toBe(['Connexion : '.UserLoginLog::METHOD_INVITATION.' (IP 127.0.0.1)']);
});

test('a role change records who changed what', function () {
    $this->user->assignRole(Role::VALIDATOR);

    saveRolesOf($this->user, [Role::ORGANIZER, Role::RECEPTION])->assertHasNoErrors();

    $log = AdminActionLog::where('action_type', AdminActionLog::ACTION_USER_ROLES_CHANGED)->sole();
    expect($log->user_id)->toBe($this->admin->id)
        ->and($log->description)->toBe('Rôles de Bob (bob@example.com) — ajouté : organizer, reception ; retiré : validator');

    Livewire::actingAs($this->admin)->test(AdminActionLogs::class)
        ->set('actionTypeFilter', AdminActionLog::ACTION_USER_ROLES_CHANGED)
        ->assertSee('Modification des rôles')
        ->assertSee($log->description);
});

test('nothing is recorded when the roles do not change or the change is refused', function () {
    $this->user->assignRole(Role::VALIDATOR);

    saveRolesOf($this->user, [Role::VALIDATOR]);
    saveRolesOf($this->admin, [])->assertHasErrors('selectedRoles');

    expect(AdminActionLog::count())->toBe(0);
});
