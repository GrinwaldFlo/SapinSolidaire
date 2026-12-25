<?php

use App\Livewire\Family\GiftRequestForm;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Season;
use App\Models\Setting;
use App\Services\AddressValidationService;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Setting::clearCache();

    $this->season = Season::create([
        'name' => 'Test Season',
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'modification_deadline' => now()->addMonth(),
    ]);

    $this->emailToken = EmailToken::createForEmail('wizard@example.com');

    $this->mock(AddressValidationService::class, function ($mock): void {
        $mock->shouldReceive('validate')
            ->andReturn(['Valide' => true, 'Message' => '', 'FormatedAddress' => []]);
    });
});

test('family multi step mode is loaded from settings', function () {
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');

    Livewire::test(GiftRequestForm::class, ['token' => $this->emailToken->token])
        ->assertSet('familyFormMultiStepEnabled', true);
});

test('multi step mode validates each page before continuing', function () {
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');

    $component = Livewire::test(GiftRequestForm::class, ['token' => $this->emailToken->token])
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->assertSet('step', 2)
        ->assertSet('familyFormCurrentStep', 1);

    $component
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 1)
        ->assertSet('fieldErrors', function (array $errors): bool {
            return isset($errors['firstName']);
        });

    $component
        ->set('firstName', 'Jean')
        ->set('lastName', 'Dupont')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 2);
});

test('multi step mode can reach summary after anonymous and child pages', function () {
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');

    Livewire::test(GiftRequestForm::class, ['token' => $this->emailToken->token])
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->set('firstName', 'Jean')
        ->set('lastName', 'Dupont')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->call('nextFamilyFormStep')
        ->call('setAnonymousChoice', true)
        ->set('children.0.first_name', 'Lina')
        ->set('children.0.gender', 'girl')
        ->set('children.0.birth_year', '2018')
        ->set('children.0.gift', 'Livre')
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 4)
        ->assertSee('Résumé');
});

test('multi step mode shows a notice and disabled fields for a child that cannot be modified', function () {
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');

    Livewire::test(GiftRequestForm::class, ['token' => $this->emailToken->token])
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->set('firstName', 'Jean')
        ->set('lastName', 'Dupont')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->call('nextFamilyFormStep')
        ->call('setAnonymousChoice', true)
        ->set('children.0.first_name', 'Lina')
        ->set('children.0.status', Child::STATUS_PRINTED)
        ->set('children.0.can_modify', false)
        ->assertSet('familyFormCurrentStep', 3)
        ->assertSee('Cet enfant ne peut plus être modifié ('.Child::statusLabels()[Child::STATUS_PRINTED].')')
        ->assertSeeHtml('disabled');
});

/** Opens the wizard on the page of the first child (no proof of habitation: step 3). */
function wizardOnFirstChildPage(EmailToken $emailToken): Testable
{
    Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, '1');

    return Livewire::test(GiftRequestForm::class, ['token' => $emailToken->token])
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->set('firstName', 'Jean')
        ->set('lastName', 'Dupont')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->call('nextFamilyFormStep')
        ->call('setAnonymousChoice', true)
        ->assertSet('familyFormCurrentStep', 3);
}

test('birth year field is a text input with a numeric keypad, not a number input', function () {
    // Safari empties a number input holding "12.10.2020": the server never saw the typed value
    wizardOnFirstChildPage($this->emailToken)
        ->assertSeeHtml('type="text" inputmode="numeric" autocomplete="off" wire:model="children.0.birth_year"')
        ->assertDontSeeHtml('type="number" wire:model="children.0.birth_year"');
});

test('child page buttons stay enabled while the child is incomplete', function () {
    wizardOnFirstChildPage($this->emailToken)
        ->assertSeeHtml('wire:click="nextFamilyFormStep"')
        ->assertDontSeeHtml('cursor-not-allowed');
});

test('continuing with an incomplete child shows the missing fields', function () {
    wizardOnFirstChildPage($this->emailToken)
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.gift', 'Lego')
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 3)
        ->assertSee('L\'année de naissance est obligatoire.');
});

test('a birth year typed as a full date keeps only its year', function (string $typed) {
    wizardOnFirstChildPage($this->emailToken)
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.birth_year', $typed)
        ->set('children.0.gift', 'Lego')
        ->call('validateChild', 0)
        ->assertSet('children.0.birth_year', '2020')
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 4)
        ->assertSee('Résumé');
})->with(['12.10.2020', '12/10/2020', '1.2.2020', '2020-10-12', ' 2020 ']);

test('a birth year that is not a 4 digit year is refused with an explanation', function (string $typed) {
    wizardOnFirstChildPage($this->emailToken)
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.birth_year', $typed)
        ->set('children.0.gift', 'Lego')
        ->call('validateChild', 0)
        ->assertSee('Indiquez uniquement l\'année de naissance sur 4 chiffres (par exemple 2020).')
        ->call('nextFamilyFormStep')
        ->assertSet('familyFormCurrentStep', 3);
})->with(['20', '2020.5', 'octobre 2020', '12.10.20']);

test('adding another child with an invalid current child shows its errors and stays on the page', function () {
    wizardOnFirstChildPage($this->emailToken)
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.birth_year', 'abc')
        ->set('children.0.gift', 'Lego')
        ->call('addChildAndContinue')
        ->assertSet('familyFormCurrentStep', 3)
        ->assertCount('children', 1)
        ->assertSee('Indiquez uniquement l\'année de naissance sur 4 chiffres (par exemple 2020).');
});

test('adding another child after a full date birth year opens the next child page', function () {
    wizardOnFirstChildPage($this->emailToken)
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.birth_year', '12.10.2020')
        ->set('children.0.gift', 'Lego')
        ->call('addChildAndContinue')
        ->assertSet('children.0.birth_year', '2020')
        ->assertCount('children', 2)
        ->assertSet('familyFormCurrentStep', 4);
});

test('a full date birth year is saved as its year on the single page form', function () {
    Livewire::test(GiftRequestForm::class, ['token' => $this->emailToken->token])
        ->call('acceptConsecutiveYears')
        ->call('acceptPickupCommitment')
        ->call('acceptCity')
        ->set('firstName', 'Jean')
        ->set('lastName', 'Dupont')
        ->set('streetName', 'Rue de Test')
        ->set('houseNo', '1')
        ->set('postalCode', '1000')
        ->set('city', 'Lausanne')
        ->set('phone', '+41791234567')
        ->set('children.0.first_name', 'Sercan')
        ->set('children.0.gender', 'boy')
        ->set('children.0.birth_year', '12.10.2020')
        ->set('children.0.gift', 'Lego')
        ->call('submit')
        ->assertSet('fieldErrors', []);

    expect(Child::where('first_name', 'Sercan')->value('birth_year'))->toBe(2020);
});
