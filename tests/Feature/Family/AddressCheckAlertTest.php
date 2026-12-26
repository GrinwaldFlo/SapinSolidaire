<?php

use App\Livewire\Admin\SettingsManagement;
use App\Livewire\Family\GiftRequestForm;
use App\Mail\AddressCheckUnavailableAlertMail;
use App\Models\EmailToken;
use App\Models\Role;
use App\Models\Season;
use App\Models\SentMailLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\AddressValidationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

beforeEach(function () {
    Mail::fake();
    Setting::clearCache();
    Cache::forget(AddressValidationService::ALERT_KEY);
    config(['services.swisspost.api_user' => 'user', 'services.swisspost.api_psw' => 'secret']);

    foreach ([Role::ADMIN, Role::ORGANIZER] as $role) {
        Role::firstOrCreate(['name' => $role]);
        User::factory()->create(['email' => "{$role}@example.com"])->assignRole($role);
    }
});

function checkAddress(): array
{
    return app(AddressValidationService::class)->validate('Place Pestalozzi', '1', '1400', 'Yverdon-les-Bains');
}

function refuseConnection(string $error): void
{
    Http::fake(fn () => throw new ConnectionException("{$error} for https://webservices.post.ch/?streetname=Place%20Pestalozzi"));
}

test('only the administrators are alerted, once per period, when addresses are not checked', function () {
    refuseConnection('cURL error 28: Operation timed out');

    expect(checkAddress()['Valide'])->toBeTrue();
    checkAddress();

    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, 1);
    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, fn ($mail) => $mail->hasTo('admin@example.com'));
    $this->assertDatabaseHas('sent_mail_logs', [
        'recipient_email' => 'admin@example.com',
        'purpose' => SentMailLog::PURPOSE_ADDRESS_CHECK_ALERT,
    ]);

    $this->travel(AddressValidationService::ALERT_INTERVAL_HOURS)->hours();
    $this->travel(1)->minutes();
    checkAddress();

    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, 2);
});

test('the alert gives the cause', function (Closure $fail, string $reason) {
    $fail();

    checkAddress();

    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, fn ($mail) => $mail->reason === $reason);
})->with([
    'certificate' => [fn () => refuseConnection('cURL error 60: SSL certificate problem'), 'connexion sécurisée refusée (certificat)'],
    'network' => [fn () => refuseConnection('cURL error 6: Could not resolve host'), 'service injoignable'],
    'credentials' => [fn () => Http::fake(['*' => Http::response('', 401)]), 'identifiants de la Poste refusés (HTTP 401)'],
    'service error' => [fn () => Http::fake(['*' => Http::response('', 503)]), 'erreur du service de la Poste (HTTP 503)'],
    'unusable answer' => [fn () => Http::fake(['*' => Http::response([])]), 'réponse inattendue du service'],
]);

test('the alert does not contain the address of the family', function () {
    refuseConnection('cURL error 60: SSL certificate problem');

    checkAddress();

    $mail = Mail::queued(AddressCheckUnavailableAlertMail::class)->first();
    $mail->assertSeeInHtml('connexion sécurisée refusée (certificat)');
    $mail->assertSeeInText('connexion sécurisée refusée (certificat)');
    $mail->assertDontSeeInHtml('Pestalozzi');
    $mail->assertDontSeeInText('Pestalozzi');
});

test('no alert is sent when Swiss Post answers, even for an unknown address', function (string $status) {
    Http::fake(['*' => Http::response(['QueryBuildingVerification4Result' => ['BuildingVerificationData' => [
        'PSTAT' => $status, 'ZipCode' => '1400',
    ]]])]);

    checkAddress();

    Mail::assertNothingQueued();
})->with(['valid' => '1', 'unknown' => '6']);

test('without credentials the check is skipped without error nor alert', function (?string $credential) {
    Http::fake();
    config(['services.swisspost.api_user' => $credential, 'services.swisspost.api_psw' => $credential]);

    expect(checkAddress()['Valide'])->toBeTrue();

    Http::assertNothingSent();
    Mail::assertNothingQueued();
})->with(['missing' => null, 'empty' => '']);

test('a failing alert does not block the family', function () {
    refuseConnection('cURL error 6: Could not resolve host');
    Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Queue down'));

    expect(checkAddress()['Valide'])->toBeTrue();
});

test('the family sees nothing when its address is not checked', function () {
    Season::create([
        'name' => 'Test Season',
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'modification_deadline' => now()->addMonth(),
    ]);
    $token = EmailToken::createForEmail('family@example.com');
    refuseConnection('cURL error 60: SSL certificate problem');

    Livewire::test(GiftRequestForm::class, ['token' => $token->token])
        ->set('streetName', 'Place Pestalozzi')
        ->set('houseNo', '1')
        ->set('postalCode', '1400')
        ->set('city', 'Yverdon-les-Bains')
        ->call('validateAddress')
        ->assertSet('fieldErrors', fn (array $errors): bool => ! isset($errors['address']))
        ->assertDontSee('connexion sécurisée refusée')
        ->assertDontSee('non vérifiée');

    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, 1);
});

test('the alert gives the local time', function () {
    $this->travelTo('2026-12-25 17:29:00');
    refuseConnection('cURL error 6: Could not resolve host');

    checkAddress();

    Mail::assertQueued(AddressCheckUnavailableAlertMail::class, fn ($mail) => $mail->failedAt === '25.12.2026 18:29');
});

test('an alert that could not be queued is tried again at the next failure', function () {
    refuseConnection('cURL error 6: Could not resolve host');
    Mail::shouldReceive('to')->twice()->andThrow(new RuntimeException('Queue down'));

    checkAddress();
    checkAddress();

    expect(Cache::has(AddressValidationService::ALERT_KEY))->toBeFalse();
});

function saveTowns(string $towns)
{
    return Livewire::actingAs(User::admins()->sole())->test(SettingsManagement::class)
        ->set('siteName', 'Nouveau nom')
        ->set('allowedCities', $towns)
        ->call('save');
}

test('the settings are saved with unchecked towns when Swiss Post is unavailable, asked only once', function () {
    $calls = 0;
    Http::fake(function () use (&$calls) {
        $calls++;
        throw new ConnectionException('cURL error 60: SSL certificate problem');
    });

    saveTowns('Lausanne, Morges, Renens')->assertHasNoErrors()
        ->assertSessionHas('message', fn (string $message): bool => str_contains($message, 'Communes non vérifiées'));

    Setting::clearCache();
    expect(Setting::getAllowedCities())->toBe(['Lausanne', 'Morges', 'Renens'])
        ->and(Setting::getSiteName())->toBe('Nouveau nom')
        ->and($calls)->toBe(1);
});

test('the settings are saved without warning when Swiss Post is not configured', function () {
    Http::fake();
    config(['services.swisspost.api_user' => null, 'services.swisspost.api_psw' => null]);

    saveTowns('Lausanne')->assertHasNoErrors()
        ->assertSessionHas('message', 'Paramètres enregistrés avec succès.');
});

test('a town without any result is still refused when Swiss Post answers', function () {
    Http::fake(['*' => Http::response([])]);

    saveTowns('Nullepart')->assertHasErrors('allowedCities');
});
