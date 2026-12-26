<?php

namespace App\Livewire\Admin;

use App\Models\Child;
use App\Models\Setting;
use App\Services\AddressValidationService;
use Livewire\Component;

class SettingsManagement extends Component
{
    public string $siteName = '';

    public string $allowedCities = '';

    public int $maxConsecutiveYears = 3;

    public int $maxChildAge = 12;

    public string $replyToEmail = '';

    public string $codePrefix = '';

    public int $codeFamilyPadding = 4;

    public bool $proofOfHabitationEnabled = false;

    public bool $familyFormMultiStepEnabled = false;

    public string $pdfStyle = 'label';

    public bool $registrationBlocked = false;

    public function mount(): void
    {
        $this->siteName = Setting::getSiteName();
        $this->allowedCities = Setting::getValue(Setting::ALLOWED_CITIES, '');
        $this->maxConsecutiveYears = Setting::getMaxConsecutiveYears();
        $this->maxChildAge = Setting::getMaxChildAge();
        $this->replyToEmail = Setting::getReplyToEmail() ?? '';
        $this->codePrefix = Setting::getCodePrefix();
        $this->codeFamilyPadding = Setting::getCodeFamilyPadding();
        $this->proofOfHabitationEnabled = Setting::isProofOfHabitationEnabled();
        $this->familyFormMultiStepEnabled = Setting::isFamilyFormMultiStepEnabled();
        $this->pdfStyle = Setting::getPdfStyle();
        $this->registrationBlocked = Setting::isRegistrationBlocked();
    }

    public function save(AddressValidationService $addressValidationService): void
    {
        $this->validate([
            'siteName' => ['required', 'string', 'max:255'],
            // 0 disables the limit; 1 would block every family that already made a request
            'maxConsecutiveYears' => ['required', 'integer', 'min:0', 'max:10', 'not_in:1'],
            'maxChildAge' => ['required', 'integer', 'min:1', 'max:25'],
            'replyToEmail' => ['nullable', 'email'],
            'codePrefix' => ['nullable', 'string', 'max:10'],
            'codeFamilyPadding' => ['required', 'integer', 'min:1', 'max:10'],
            'pdfStyle' => ['required', 'in:label,grid'],
        ], [
            'maxConsecutiveYears.min' => 'Saisissez 0 pour désactiver la limite, ou une valeur entre 2 et 10.',
            'maxConsecutiveYears.not_in' => 'Saisissez 0 pour désactiver la limite, ou une valeur entre 2 et 10.',
            'maxConsecutiveYears.max' => 'Saisissez 0 pour désactiver la limite, ou une valeur entre 2 et 10.',
        ]);

        $cities = array_filter(array_map('trim', explode(',', $this->allowedCities)), fn ($c) => $c !== '');
        sort($cities, SORT_STRING | SORT_FLAG_CASE);

        $invalidCities = [];
        $cityWarning = '';
        foreach ($cities as $city) {
            $result = $addressValidationService->validateTown($city);
            if (! $result['Valide']) {
                $invalidCities[] = "{$city}";
            } elseif ($result['Message'] !== '') {
                $cityWarning = ' '.$result['Message'];
            }
        }

        if (! empty($invalidCities)) {
            $this->addError('allowedCities', 'Ville(s) invalide(s) : '.implode(', ', $invalidCities));

            return;
        }

        Setting::setValue(Setting::SITE_NAME, $this->siteName);
        Setting::setValue(Setting::ALLOWED_CITIES, implode(', ', $cities));
        Setting::setValue(Setting::MAX_CONSECUTIVE_YEARS, $this->maxConsecutiveYears);
        Setting::setValue(Setting::MAX_CHILD_AGE, $this->maxChildAge);
        Setting::setValue(Setting::REPLY_TO_EMAIL, $this->replyToEmail);
        $oldPrefix = Setting::getCodePrefix();
        $oldPadding = Setting::getCodeFamilyPadding();

        Setting::setValue(Setting::CODE_PREFIX, $this->codePrefix);
        Setting::setValue(Setting::CODE_FAMILY_PADDING, $this->codeFamilyPadding);

        if ($oldPrefix !== $this->codePrefix || $oldPadding !== $this->codeFamilyPadding) {
            Child::regenerateAllCodes($this->codePrefix, $this->codeFamilyPadding);
        }

        Setting::setValue(Setting::PROOF_OF_HABITATION_ENABLED, $this->proofOfHabitationEnabled ? '1' : '0');
        Setting::setValue(Setting::FAMILY_FORM_MULTI_STEP_ENABLED, $this->familyFormMultiStepEnabled ? '1' : '0');
        Setting::setValue(Setting::PDF_STYLE, $this->pdfStyle);
        Setting::setValue(Setting::REGISTRATION_BLOCKED, $this->registrationBlocked ? '1' : '0');

        session()->flash('message', 'Paramètres enregistrés avec succès.'.$cityWarning);

        $this->redirectRoute('admin.dashboard');
    }

    public function render()
    {
        return view('livewire.admin.settings-management');
    }
}
