<?php

namespace App\Livewire\Family;

use App\Livewire\Family\Concerns\HandlesGiftRequestEligibility;
use App\Livewire\Family\Concerns\HandlesGiftRequestShared;
use App\Livewire\Family\Concerns\HandlesGiftRequestWizard;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\GiftRequest;
use App\Models\RegistrationFunnelCounter;
use App\Models\Season;
use App\Models\Setting;
use App\Services\CustomText;
use App\Services\PhoneValidationService;
use App\Services\SeasonService;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

#[Layout('layouts.family')]
class GiftRequestForm extends Component
{
    use HandlesGiftRequestEligibility;
    use HandlesGiftRequestShared;
    use HandlesGiftRequestWizard;
    use WithFileUploads;

    // Token and email: locked, the email identifies the family that submit() overwrites
    #[Locked]
    public string $token;

    #[Locked]
    public string $email = '';

    // States
    public int $step = 1; // 1: eligibility, 2: form

    #[Locked]
    public bool $tokenValid = false;

    /** A family that already has a request this season is not counted in the registration statistics. */
    #[Locked]
    public bool $tracksRegistrationFunnel = false;

    public bool $consecutiveYearsAccepted = false;

    public bool $pickupCommitmentAccepted = false;

    public bool $cityAccepted = false;

    public bool $cityConfirmed = false;

    public bool $showCityConfirmation = false;

    public bool $isModifying = false;

    #[Locked]
    public bool $canModify = true;

    #[Locked]
    public ?string $registrationClosedMessage = null;

    /** Set when the season gift limit is reached: a registered family can no longer add children. */
    #[Locked]
    public ?string $giftLimitMessage = null;

    public bool $submitted = false;

    #[Locked]
    public bool $isPermanentlyRejected = false;

    #[Locked]
    public bool $consecutiveYearsLimitReached = false;

    public string $organizerEmail = '';

    public ?string $rejectionComment = null;

    // Family data
    public string $firstName = '';

    public string $lastName = '';

    public string $streetName = '';

    public string $houseNo = '';

    public string $postalCode = '';

    public string $city = '';

    public string $phone = '';

    public bool $isAnonymous = false;

    // Proof of habitation
    public $proofOfHabitation = null;

    // Locked: either one would let the browser skip the required proof
    #[Locked]
    public bool $proofOfHabitationEnabled = false;

    #[Locked]
    public ?string $existingProofPath = null;

    // Real-time validation tracking
    public array $touchedFields = [];

    public array $fieldErrors = [];

    public bool $hasAttemptedSubmit = false;

    // Children
    public array $children = [];

    public int $childCount = 1;

    // Season
    public ?Season $season = null;

    public ?Family $family = null;

    public ?GiftRequest $giftRequest = null;

    // Settings (0: consecutive years limit disabled, the condition is not shown)
    #[Locked]
    public int $maxConsecutiveYears = 3;

    public int $maxChildAge = 12;

    public array $allowedCities = [];

    public string $selectedCity = '';

    public array $giftSuggestions = [];

    public array $giftRestrictions = [];

    public array $giftsWithShoeSize = [];

    public array $giftsWithSize = [];

    public string $pickupConditionDateText = '';

    public string $pickupConditionAddressText = '';

    public bool $familyFormMultiStepEnabled = false;

    public int $familyFormCurrentStep = 1;

    public function mount(string $token): void
    {
        try {
            $this->token = $token;

            $emailToken = EmailToken::findValidToken($token);
            if (! $emailToken) {
                $this->tokenValid = false;

                return;
            }

            $this->email = $emailToken->email;
            $this->tokenValid = true;

            $seasonService = app(SeasonService::class);
            $status = $seasonService->getCurrentStatus();

            if ($status['status'] !== 'active') {
                $this->tokenValid = false;

                return;
            }

            $this->season = $status['season'];
            $this->organizerEmail = $this->season->responsible_email ?? '';
            $this->pickupConditionAddressText = trim((string) ($this->season->pickup_address ?? ''));
            $this->pickupConditionDateText = $this->buildPickupConditionDateText();

            $this->maxConsecutiveYears = Setting::getMaxConsecutiveYears();
            // Disabled limit: nothing to accept, the step is skipped
            $this->consecutiveYearsAccepted = ! Setting::isConsecutiveYearsLimitEnabled();
            $this->maxChildAge = Setting::getMaxChildAge();
            $this->allowedCities = Setting::getAllowedCities();
            $this->giftSuggestions = Setting::getGiftSuggestions();
            $this->giftRestrictions = Setting::getGiftRestrictions();
            $this->giftsWithShoeSize = Setting::getGiftsWithShoeSize();
            $this->giftsWithSize = Setting::getGiftsWithSize();
            $this->proofOfHabitationEnabled = Setting::isProofOfHabitationEnabled();
            $this->familyFormMultiStepEnabled = Setting::isFamilyFormMultiStepEnabled();

            $hasRequest = $this->hasRequestForSeason();
            $this->tracksRegistrationFunnel = ! $hasRequest;
            $this->recordFunnelStep(RegistrationFunnelCounter::STEP_LINK_OPENED);

            $this->blockIfRegistrationClosed($hasRequest);

            $this->family = Family::where('email', $this->email)->first();

            if ($this->family) {
                if ($this->blockIfExcluded($this->family)) {
                    $this->recordFunnelStep(RegistrationFunnelCounter::BLOCKED_EXCLUDED);

                    return;
                }

                if ($this->blockIfConsecutiveYearsLimitReached($this->family)) {
                    $this->recordFunnelStep(RegistrationFunnelCounter::BLOCKED_CONSECUTIVE_YEARS);

                    return;
                }

                $this->firstName = $this->family->first_name ?? '';
                $this->lastName = $this->family->last_name ?? '';
                $this->streetName = $this->family->street_name ?? '';
                $this->houseNo = $this->family->house_no ?? '';
                $this->postalCode = $this->family->postal_code ?? '';
                $this->city = $this->family->city ?? '';

                $rawPhone = $this->family->phone ?? '';
                $phoneService = app(PhoneValidationService::class);
                $this->phone = ($rawPhone && ($formatted = $phoneService->formatInternational($rawPhone)))
                    ? $formatted
                    : $rawPhone;

                $this->giftRequest = $this->family->getRequestForSeason($this->season);

                if ($this->giftRequest) {
                    $this->isModifying = true;
                    $this->existingProofPath = $this->giftRequest->proof_of_habitation_path;

                    $this->loadChildrenFromRequest();

                    if (! empty($this->children)) {
                        $this->isAnonymous = $this->children[0]['anonymous'] ?? false;
                    }

                    $this->step = 2;
                    $this->consecutiveYearsAccepted = true;
                    $this->pickupCommitmentAccepted = true;
                    $this->cityAccepted = true;
                    $this->cityConfirmed = true;
                }
            }

            if (! $this->canModify) {
                $this->recordFunnelStep(RegistrationFunnelCounter::BLOCKED_REGISTRATION_CLOSED);
            }

            if (empty($this->children)) {
                $this->appendEmptyChild();
            }
        } catch (\Throwable $e) {
            Log::error('GiftRequestForm mount error: '.$e->getMessage(), [
                'token' => $token,
                'exception' => $e,
            ]);
            $this->tokenValid = false;
        }
    }

    #[Computed]
    public function years(): array
    {
        $currentYear = date('Y');

        return range($currentYear - $this->maxConsecutiveYears + 1, $currentYear - 1);
    }

    public function render()
    {
        return view('livewire.family.gift-request-form', [
            'statusText' => $this->statusText(),
        ]);
    }

    /**
     * Custom text of the final state shown instead of the form (same precedence as the view),
     * built only for that state to avoid loading unused texts on every request.
     */
    private function statusText(): string
    {
        return match (true) {
            ! $this->tokenValid => '',
            $this->isPermanentlyRejected => CustomText::get(CustomText::FORM_PERMANENTLY_REJECTED),
            $this->consecutiveYearsLimitReached => CustomText::get(CustomText::FORM_CONSECUTIVE_YEARS_REACHED, [
                'annees' => implode(' et en ', $this->years),
            ]),
            $this->submitted => CustomText::get(CustomText::FORM_SUBMITTED),
            default => '',
        };
    }
}
