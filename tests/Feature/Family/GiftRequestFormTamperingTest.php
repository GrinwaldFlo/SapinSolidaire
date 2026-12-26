<?php

use App\Livewire\Family\GiftRequestForm;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Models\Setting;
use App\Services\AddressValidationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Setting::clearCache();

    $this->season = Season::create([
        'name' => 'Noël 2026',
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'modification_deadline' => now()->addMonth(),
    ]);

    $this->victim = Family::create([
        'email' => 'victim@example.com',
        'first_name' => 'Victim',
        'last_name' => 'Family',
        'street_name' => 'Rue',
        'house_no' => '1',
        'postal_code' => '1000',
        'city' => 'Lausanne',
        'phone' => '+41791234567',
    ]);

    $request = GiftRequest::create([
        'family_id' => $this->victim->id,
        'season_id' => $this->season->id,
        'status' => GiftRequest::STATUS_PENDING,
    ]);

    $this->victimChild = Child::create([
        'gift_request_id' => $request->id,
        'first_name' => 'Lea',
        'gender' => Child::GENDER_GIRL,
        'birth_year' => 2018,
        'gift' => 'Livre',
    ]);

    $this->attackerToken = EmailToken::createForEmail('attacker@example.com');

    $this->mock(AddressValidationService::class)
        ->shouldReceive('validate')
        ->andReturn([
            'Valide' => true,
            'Message' => '',
            'FormatedAddress' => [],
        ]);
});

/**
 * Fill a form that passes every validation, then submit it.
 *
 * @param  array<string, mixed>  $overrides  Fields set just before submitting
 */
function submitCompleteFamilyForm(Testable $component, array $overrides = []): void
{
    $component
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->set('firstName', 'Paul')
        ->set('lastName', 'Martin')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->set('children.0.first_name', 'Emma')
        ->set('children.0.gender', Child::GENDER_GIRL)
        ->set('children.0.birth_year', '2018')
        ->set('children.0.gift', 'Livre')
        ->set($overrides)
        ->call('submit');
}

test('the family email cannot be changed from the browser', function () {
    Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('email', 'victim@example.com');
})->throws(CannotUpdateLockedPropertyException::class);

test('the access token cannot be changed from the browser', function () {
    Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('token', 'another-token');
})->throws(CannotUpdateLockedPropertyException::class);

test('another family data is left untouched after a tampering attempt', function () {
    try {
        Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
            ->set('email', 'victim@example.com')
            ->call('submit');
    } catch (CannotUpdateLockedPropertyException) {
        // expected
    }

    expect($this->victim->fresh()->first_name)->toBe('Victim');
    expect(Child::find($this->victimChild->id))->not->toBeNull();
});

test('the token validity cannot be changed from the browser', function () {
    Livewire::test(GiftRequestForm::class, ['token' => 'invalid-token'])
        ->set('tokenValid', true);
})->throws(CannotUpdateLockedPropertyException::class);

test('the existing proof path cannot be changed from the browser', function () {
    Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('existingProofPath', 'proof-of-habitation/fake.jpg');
})->throws(CannotUpdateLockedPropertyException::class);

test('the proof requirement cannot be disabled from the browser', function () {
    Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('proofOfHabitationEnabled', false);
})->throws(CannotUpdateLockedPropertyException::class);

test('submit does nothing with an invalid token', function () {
    $familyCount = Family::count();

    submitCompleteFamilyForm(Livewire::test(GiftRequestForm::class, ['token' => 'invalid-token']));

    expect(Family::count())->toBe($familyCount);
    expect(GiftRequest::count())->toBe(1);
});

test('submit does nothing when no season is active', function () {
    $this->season->update(['start_date' => now()->addWeek(), 'end_date' => now()->addMonth()]);
    $familyCount = Family::count();

    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->assertSet('tokenValid', false);
    submitCompleteFamilyForm($component);

    expect(Family::count())->toBe($familyCount);
    expect(Family::where('email', 'attacker@example.com')->exists())->toBeFalse();
});

test('submit still works with a valid token', function () {
    submitCompleteFamilyForm(Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]));

    expect(Family::where('email', 'attacker@example.com')->exists())->toBeTrue();
});

/**
 * Setting, answer breaking its rule, form property a browser would change to get around it, error expected.
 */
dataset('eligibility rules', fn () => [
    'town' => [Setting::ALLOWED_CITIES, 'Yverdon', ['city' => 'Lausanne', 'cityConfirmed' => true], 'allowedCities', ['Lausanne'], 'city'],
    'age' => [Setting::MAX_CHILD_AGE, '5', ['children.0.birth_year' => (string) (now()->year - 10)], 'maxChildAge', 30, 'children.0.birth_year'],
    'forbidden gift' => [Setting::GIFT_RESTRICTIONS, 'console', ['children.0.gift' => 'Console'], 'giftRestrictions', [], 'children.0.gift'],
    'shoe size' => [Setting::GIFTS_WITH_SHOE_SIZE, 'patin', ['children.0.gift' => 'Patins'], 'giftsWithShoeSize', ['x'], 'children.0.shoe_size'],
    'clothing size' => [Setting::GIFTS_WITH_SIZE, 'veste', ['children.0.gift' => 'Veste'], 'giftsWithSize', [], 'children.0.height'],
]);

test('an eligibility rule cannot be changed from the browser', function (string $setting, string $value, array $answers, string $property, mixed $tampered) {
    Setting::setValue($setting, $value);
    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]);

    expect(fn () => submitCompleteFamilyForm($component, [$property => $tampered, ...$answers]))
        ->toThrow(CannotUpdateLockedPropertyException::class)
        ->and(Family::where('email', 'attacker@example.com')->exists())->toBeFalse();
})->with('eligibility rules');

test('submit applies the current settings, even changed since the form was opened', function (string $setting, string $value, array $answers, string $property, mixed $tampered, string $error) {
    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]);
    Setting::setValue($setting, $value);

    submitCompleteFamilyForm($component, $answers);

    expect(array_keys($component->get('fieldErrors')))->toContain($error)
        ->and(Family::where('email', 'attacker@example.com')->exists())->toBeFalse();
})->with('eligibility rules');

test('an answer respecting the rules is accepted', function () {
    Setting::setValue(Setting::ALLOWED_CITIES, 'Yverdon, Lausanne');
    Setting::setValue(Setting::MAX_CHILD_AGE, '12');
    Setting::setValue(Setting::GIFT_RESTRICTIONS, 'console');
    Setting::setValue(Setting::GIFTS_WITH_SIZE, 'veste');

    submitCompleteFamilyForm(Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]), [
        'cityConfirmed' => true,
        'children.0.birth_year' => (string) (now()->year - 12),
        'children.0.gift' => 'Veste',
        'children.0.height' => '150',
    ]);

    expect(Family::where('email', 'attacker@example.com')->exists())->toBeTrue();
});

test('a child of another family cannot be changed through its id', function () {
    submitCompleteFamilyForm(Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]), [
        'children.0.id' => $this->victimChild->id,
    ]);

    expect($this->victimChild->fresh()->first_name)->toBe('Lea');
});

test('a proof made mandatory while the form is open is asked at submit', function () {
    Storage::fake('local');
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');
    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('familyFormCurrentStep', 4);
    Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, '1');

    submitCompleteFamilyForm($component);

    expect(array_keys($component->get('fieldErrors')))->toBe(['proofOfHabitation'])
        ->and(Family::where('email', 'attacker@example.com')->exists())->toBeFalse();
    // The wizard shows the page where the proof is given
    $component->assertSet('familyFormCurrentStep', 2)->assertSee('Justificatif');

    $component->set('proofOfHabitation', UploadedFile::fake()->image('proof.jpg'))->call('submit');

    expect(GiftRequest::whereNotNull('proof_of_habitation_path')->count())->toBe(1);
});

test('a proof no longer mandatory does not block the submission nor is it kept', function () {
    Storage::fake('local');
    Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, '1');
    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token]);
    submitCompleteFamilyForm($component);
    expect(array_keys($component->get('fieldErrors')))->toBe(['proofOfHabitation']);

    $component->set('proofOfHabitation', UploadedFile::fake()->image('proof.jpg'));
    Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, '0');
    $component->call('submit')->assertSet('submitted', true);

    expect(GiftRequest::whereNotNull('proof_of_habitation_path')->count())->toBe(0);
});

test('the wizard stays on the same page when the proof requirement changes', function (string $before, string $after, int $step, int $expected) {
    Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, $before);
    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->attackerToken->token])
        ->set('familyFormCurrentStep', $step);
    Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, $after);

    // What submit() does first
    (fn () => $this->loadEligibilityRules())->call($component->instance());

    expect($component->instance()->familyFormCurrentStep)->toBe($expected);
})->with([
    'added, family page' => ['0', '1', 1, 1],
    'added, anonymous page' => ['0', '1', 2, 3],
    'added, summary' => ['0', '1', 4, 5],
    'removed, proof page' => ['1', '0', 2, 2],
    'removed, summary' => ['1', '0', 5, 4],
]);
