<?php

namespace App\Livewire\Family\Concerns;

use App\Models\RegistrationFunnelCounter;

trait HandlesGiftRequestWizard
{
    private const PROOF_STEP = 2;

    public function nextFamilyFormStep(): void
    {
        $this->hasAttemptedSubmit = true;

        if ($this->isFamilyFormOnFamilyStep()) {
            $this->validateFamilyFields();
            $this->validatePhone();
            $this->validateAddress();
            $this->validateCity();

            if (isset($this->fieldErrors['firstName']) || isset($this->fieldErrors['lastName']) || isset($this->fieldErrors['phone']) || isset($this->fieldErrors['address']) || isset($this->fieldErrors['city'])) {
                return;
            }

            $this->recordFunnelStep(RegistrationFunnelCounter::STEP_FAMILY_INFO_COMPLETED);
        } elseif ($this->isFamilyFormOnProofStep()) {
            $this->validateProofOfHabitation();
            $this->validateProofFile();

            if (isset($this->fieldErrors['proofOfHabitation'])) {
                return;
            }

            $this->recordFunnelStep(RegistrationFunnelCounter::STEP_PROOF_COMPLETED);
        } elseif (($childIndex = $this->getFamilyFormCurrentChildIndex()) !== null) {
            if (! $this->validateWizardChild($childIndex)) {
                return;
            }
        }

        if ($this->isFamilyFormOnAnonymousStep()) {
            return;
        }

        $maxStep = $this->getFamilyFormSummaryStep();
        $this->familyFormCurrentStep = min($this->familyFormCurrentStep + 1, $maxStep);

        if ($this->isFamilyFormOnSummaryStep()) {
            $this->recordFunnelStep(RegistrationFunnelCounter::STEP_CHILDREN_COMPLETED);
        }
    }

    public function previousFamilyFormStep(): void
    {
        $this->familyFormCurrentStep = max(1, $this->familyFormCurrentStep - 1);
    }

    public function setAnonymousChoice(bool $isAnonymous): void
    {
        $this->isAnonymous = $isAnonymous;

        $this->children = array_map(function (array $child): array {
            $child['anonymous'] = $this->isAnonymous;

            return $child;
        }, $this->children);

        $this->recordFunnelStep(RegistrationFunnelCounter::STEP_ANONYMOUS_CHOICE_MADE);

        $this->familyFormCurrentStep = min($this->familyFormCurrentStep + 1, $this->getFamilyFormSummaryStep());
    }

    public function goToFamilyInformationStep(): void
    {
        $this->familyFormCurrentStep = 1;
    }

    /**
     * Requirement changed by an admin while the form is open: the proof page appears or disappears, the family
     * stays on the page it was on.
     */
    protected function applyProofRequirement(bool $enabled): void
    {
        if ($enabled === $this->proofOfHabitationEnabled) {
            return;
        }

        if ($enabled && $this->familyFormCurrentStep >= self::PROOF_STEP) {
            $this->familyFormCurrentStep++;
        } elseif (! $enabled) {
            // A file no longer asked for is not kept
            $this->proofOfHabitation = null;

            if ($this->familyFormCurrentStep > self::PROOF_STEP) {
                $this->familyFormCurrentStep--;
            }
        }

        $this->proofOfHabitationEnabled = $enabled;
    }

    /**
     * Show the page of the missing or refused proof (its field is not on the summary).
     */
    protected function goToProofStep(): void
    {
        $this->familyFormCurrentStep = self::PROOF_STEP;
    }

    public function goToFamilyFormChildStep(int $index): void
    {
        if ($index < 0 || $index >= count($this->children)) {
            return;
        }

        $this->familyFormCurrentStep = $this->getFamilyFormChildrenStartStep() + $index;
    }

    public function addChildAndContinue(): void
    {
        $currentChildIndex = $this->getFamilyFormCurrentChildIndex();
        if ($currentChildIndex === null || ! $this->validateWizardChild($currentChildIndex)) {
            return;
        }

        $summaryStepBefore = $this->getFamilyFormSummaryStep();
        $this->addChild();

        $this->familyFormCurrentStep = $summaryStepBefore;
    }

    public function isFamilyFormOnFamilyStep(): bool
    {
        return $this->familyFormCurrentStep === 1;
    }

    public function isFamilyFormOnProofStep(): bool
    {
        return $this->proofOfHabitationEnabled && $this->familyFormCurrentStep === self::PROOF_STEP;
    }

    public function isFamilyFormOnAnonymousStep(): bool
    {
        return $this->familyFormCurrentStep === $this->getFamilyFormAnonymousStep();
    }

    public function isFamilyFormOnSummaryStep(): bool
    {
        return $this->familyFormCurrentStep === $this->getFamilyFormSummaryStep();
    }

    public function getFamilyFormCurrentChildIndex(): ?int
    {
        $childrenStart = $this->getFamilyFormChildrenStartStep();
        $summaryStep = $this->getFamilyFormSummaryStep();

        if ($this->familyFormCurrentStep < $childrenStart || $this->familyFormCurrentStep >= $summaryStep) {
            return null;
        }

        return $this->familyFormCurrentStep - $childrenStart;
    }

    public function getFamilyFormChildrenStartStep(): int
    {
        return $this->proofOfHabitationEnabled ? 4 : 3;
    }

    public function getFamilyFormAnonymousStep(): int
    {
        return $this->proofOfHabitationEnabled ? 3 : 2;
    }

    public function getFamilyFormSummaryStep(): int
    {
        return $this->getFamilyFormChildrenStartStep() + count($this->children);
    }

    public function getFamilyFormStepCount(): int
    {
        return 3 + ($this->proofOfHabitationEnabled ? 1 : 0) + count($this->children);
    }

    /**
     * Validate the child of the current wizard page and show its errors: the page buttons
     * stay enabled, so the family always learns why it cannot continue.
     */
    protected function validateWizardChild(int $index): bool
    {
        $this->validateChild($index, true);
        $this->validateChildrenDuplicates();

        foreach (self::CHILD_FIELDS as $field) {
            if (isset($this->fieldErrors["children.{$index}.{$field}"])) {
                return false;
            }
        }

        return true;
    }
}
