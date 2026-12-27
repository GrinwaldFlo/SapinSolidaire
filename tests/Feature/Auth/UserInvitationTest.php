<?php

use App\Livewire\Admin\UserInvitations;
use App\Livewire\Admin\UserManagement;
use App\Mail\UserInvitationMail;
use App\Models\AdminActionLog;
use App\Models\Role;
use App\Models\SentMailLog;
use App\Models\User;
use App\Models\UserInvitation;
use App\Services\UserInvitationService;
use Database\Seeders\RoleSeeder;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    Mail::fake();

    $this->admin = User::factory()->create(['name' => 'Alice']);
    $this->admin->assignRole(Role::ADMIN);
});

/**
 * Invite through the service and return the link of the email.
 */
function invitationUrl(array $roles = [Role::ORGANIZER], string $email = 'new@example.com'): string
{
    app(UserInvitationService::class)->invite($email, $roles, test()->admin);

    return lastInvitationUrl();
}

function lastInvitationUrl(): string
{
    return Mail::queued(UserInvitationMail::class)->last()->invitationUrl;
}

function acceptanceForm(array $overrides = []): array
{
    return ['name' => 'Bob', 'password' => 'password', 'password_confirmation' => 'password', ...$overrides];
}

test('public registration does not exist', function () {
    expect(Route::has('register'))->toBeFalse();

    $this->get('/register')->assertNotFound();
    $this->post('/register', acceptanceForm(['email' => 'new@example.com']))->assertNotFound();
    $this->get(route('login'))->assertOk()->assertDontSee('/register');

    expect(User::count())->toBe(1);
});

test('an admin invites a user with roles', function () {
    Livewire::actingAs($this->admin)->test(UserInvitations::class)
        ->set('email', ' New@Example.com ')
        ->set('selectedRoles', [Role::ORGANIZER, Role::RECEPTION])
        ->call('invite')
        ->assertHasNoErrors()
        ->assertSee('new@example.com');

    $invitation = UserInvitation::sole();
    $token = basename(lastInvitationUrl());

    expect($invitation->email)->toBe('new@example.com')
        ->and($invitation->roles)->toBe([Role::ORGANIZER, Role::RECEPTION])
        ->and($invitation->expires_at->isSameDay(now()->addDays(7)))->toBeTrue()
        ->and($invitation->token_hash)->not->toBe($token)
        ->and(SentMailLog::where('purpose', SentMailLog::PURPOSE_USER_INVITATION)->count())->toBe(1)
        ->and(AdminActionLog::where('action_type', AdminActionLog::ACTION_USER_INVITATION)->sole()->description)->not->toContain($token);
    Mail::assertQueued(UserInvitationMail::class, fn ($mail) => $mail->hasTo('new@example.com'));
});

test('an invalid invitation is refused', function (string $email, array $roles, string $error) {
    User::factory()->create(['email' => 'Known@example.com']);
    invitationUrl(email: 'invited@example.com');

    Livewire::actingAs($this->admin)->test(UserInvitations::class)
        ->set('email', $email)
        ->set('selectedRoles', $roles)
        ->call('invite')
        ->assertHasErrors($error);

    expect(UserInvitation::count())->toBe(1);
})->with([
    'invalid email' => ['nope', [Role::ORGANIZER], 'email'],
    'existing account' => ['known@example.com', [Role::ORGANIZER], 'email'],
    'already invited' => ['invited@example.com', [Role::ORGANIZER], 'email'],
    'no role' => ['new@example.com', [], 'selectedRoles'],
    'unknown role' => ['new@example.com', ['superadmin'], 'selectedRoles.0'],
]);

test('only an admin can open the page and use its invitation actions', function () {
    $organizer = User::factory()->create();
    $organizer->assignRole(Role::ORGANIZER);

    $this->actingAsVerified($organizer)->get(route('admin.users'))->assertForbidden();

    // Page opened as admin, role lost since: the action of the nested component is refused
    $html = $this->actingAsVerified($this->admin)->get(route('admin.users'))->assertOk()->getContent();
    $nested = substr($html, strrpos(substr($html, 0, strpos($html, 'Inviter un utilisateur')), 'wire:snapshot'));
    $organizer->assignRole(Role::ADMIN);
    $this->admin->removeRole(Role::ADMIN);

    callLivewireAction($this, $nested, 'invite')->assertForbidden();
});

test('the invited person creates the account with the email and roles of the invitation', function () {
    $url = invitationUrl();

    $this->get($url)->assertOk()->assertSee('new@example.com')->assertHeader('Referrer-Policy', 'no-referrer');

    $this->post($url, acceptanceForm(['email' => 'other@example.com', 'roles' => [Role::ADMIN]]))
        ->assertRedirect(route('dashboard'));

    $user = User::where('email', 'new@example.com')->sole();
    $this->assertAuthenticatedAs($user);

    expect($user->roles->pluck('name')->all())->toBe([Role::ORGANIZER])
        ->and($user->email_verified_at)->not->toBeNull()
        ->and(User::where('email', 'other@example.com')->exists())->toBeFalse();
});

test('a link works only once', function () {
    $url = invitationUrl();
    $this->post($url, acceptanceForm());
    auth()->logout();

    $this->get($url)->assertNotFound()->assertSee('Invitation non valable');
    $this->post($url, acceptanceForm(['name' => 'Eve']))->assertRedirect($url);

    $this->assertGuest();
    expect(User::count())->toBe(2);
});

test('an expired, revoked or replaced link is refused', function (Closure $invalidate) {
    $url = invitationUrl();
    $invalidate(UserInvitation::sole());

    $this->get($url)->assertNotFound();
    $this->post($url, acceptanceForm())->assertRedirect($url);

    expect(User::count())->toBe(1);
})->with([
    'expired' => [fn () => test()->travel(8)->days()],
    'revoked' => [fn ($invitation) => Livewire::actingAs(test()->admin)->test(UserInvitations::class)->call('revoke', $invitation->id) && auth()->logout()],
    'replaced' => [fn ($invitation) => Livewire::actingAs(test()->admin)->test(UserInvitations::class)->call('resend', $invitation->id) && auth()->logout()],
]);

test('resending an expired invitation gives a new working link', function () {
    invitationUrl();
    $this->travel(8)->days();

    Livewire::actingAs($this->admin)->test(UserInvitations::class)
        ->assertSee('Expirée')
        ->call('resend', UserInvitation::sole()->id);
    auth()->logout();

    $this->get(lastInvitationUrl())->assertOk();
});

test('the name and the password are checked', function () {
    $url = invitationUrl();

    $this->post($url, acceptanceForm(['name' => '', 'password_confirmation' => 'different']))
        ->assertSessionHasErrors(['name', 'password']);

    expect(User::count())->toBe(1)->and(UserInvitation::count())->toBe(1);
});

test('the invitation email shows the link and is encrypted in the queue', function () {
    $mail = new UserInvitationMail('https://example.com/invitation/abc', 'Alice');

    $mail->assertSeeInHtml('https://example.com/invitation/abc');
    $mail->assertSeeInText('https://example.com/invitation/abc');
    $mail->assertSeeInHtml('Alice');
    expect($mail)->toBeInstanceOf(ShouldBeEncrypted::class);
});

test('the last admin keeps the admin role', function () {
    Livewire::actingAs($this->admin)->test(UserManagement::class)
        ->call('editRoles', $this->admin->id)
        ->set('selectedRoles', [Role::ORGANIZER])
        ->call('saveRoles')
        ->assertHasErrors('selectedRoles');
    expect($this->admin->isAdmin())->toBeTrue();

    User::factory()->create()->assignRole(Role::ADMIN);

    Livewire::actingAs($this->admin)->test(UserManagement::class)
        ->call('editRoles', $this->admin->id)
        ->set('selectedRoles', [Role::ORGANIZER])
        ->call('saveRoles')
        ->assertHasNoErrors();
    expect($this->admin->isAdmin())->toBeFalse();
});

test('the last admin cannot delete their account', function () {
    Livewire::actingAs($this->admin)->test('pages::settings.delete-user-form')
        ->set('password', 'password')
        ->call('deleteUser')
        ->assertHasErrors('password');

    expect($this->admin->fresh())->not->toBeNull()->and(auth()->check())->toBeTrue();
});

test('the command creates the first admin, only once', function () {
    $answer = fn (string $confirmation) => $this->artisan('users:create-admin')
        ->expectsQuestion('Nom', 'Root')
        ->expectsQuestion('Adresse e-mail', 'Root@example.com')
        ->expectsQuestion('Mot de passe', 'password')
        ->expectsQuestion('Confirmer le mot de passe', $confirmation);

    $this->artisan('users:create-admin')->assertFailed();

    // New installation, roles not seeded yet
    User::query()->delete();
    Role::query()->delete();

    $answer('different')->assertFailed();
    expect(User::count())->toBe(0);

    $answer('password')->assertSuccessful();
    expect(User::where('email', 'root@example.com')->sole()->isAdmin())->toBeTrue();
    expect(AdminActionLog::where('action_type', AdminActionLog::ACTION_USER_ROLES_CHANGED)->sole()->description)
        ->toContain('Premier administrateur')->toContain('root@example.com');
});
