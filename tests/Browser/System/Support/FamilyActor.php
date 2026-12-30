<?php

namespace Tests\Browser\System\Support;

/**
 * A family using the public site in its own browser tab (multi-step form, as configured by TestSettings).
 */
final class FamilyActor
{
    public const PROOF_FILE = __DIR__.'/../fixtures/justificatif.png';

    public ?BrowserSession $browser = null;

    public function __construct(public readonly TestFamily $family)
    {
        //
    }

    /**
     * Full registration: access link, conditions, family information, proof, children, submission.
     */
    public function register(): self
    {
        return $this->requestAccessLink()
            ->openLinkFromLatestMail()
            ->acceptConditions()
            ->fillFamilyInformation()
            ->uploadProof()
            ->chooseAnonymous($this->family->anonymous)
            ->fillChildren()
            ->submit();
    }

    public function requestAccessLink(): self
    {
        return $this->fillAccessLinkForm()->sendAccessLinkForm();
    }

    public function fillAccessLinkForm(): self
    {
        $this->browser = BrowserSession::open('/');
        $this->browser->see('Demande de cadeau')->fill('#email', $this->family->email);

        return $this;
    }

    public function sendAccessLinkForm(): self
    {
        $this->browser->clickButton("Recevoir le lien d'accès")->see('E-mail envoyé');

        return $this;
    }

    public function openLinkFromLatestMail(): self
    {
        $mail = Mailbox::latestFor($this->family->email);

        return $this->openLink($mail->formLink());
    }

    public function openLink(string $path): self
    {
        $this->browser ??= BrowserSession::open($path);
        $this->browser->go($path);

        return $this;
    }

    public function acceptConditions(): self
    {
        $this->browser->see('Conditions');

        return $this->acceptConsecutiveYears()->acceptPickup()->chooseCity()->confirmCity();
    }

    public function acceptConsecutiveYears(): self
    {
        if (TestSettings::MAX_CONSECUTIVE_YEARS > 0) {
            $this->browser->see("Nombre d'années consécutives")->clickButton("J'ai compris");
        }

        $this->browser->see('Retrait du cadeau');

        return $this;
    }

    public function acceptPickup(): self
    {
        $this->browser->clickButton('Je confirme')->see('Zone géographique');

        return $this;
    }

    public function chooseCity(): self
    {
        $this->browser->select(BrowserSession::model('selectedCity'), $this->family->city);

        return $this;
    }

    public function confirmCity(): self
    {
        $this->browser->clickButton('Je confirme')->see('Informations de la famille');

        return $this;
    }

    public function fillFamilyInformation(): self
    {
        $this->fillFamilyFields()->browser->clickButton('Continuer');

        return $this;
    }

    public function fillFamilyFields(): self
    {
        $this->browser
            ->fill('#firstNameWizard', $this->family->firstName)
            ->fill('#lastNameWizard', $this->family->lastName)
            ->fill('#streetNameWizard', $this->family->streetName)
            ->fill('#houseNoWizard', $this->family->houseNo)
            ->fill('#postalCodeWizard', $this->family->postalCode)
            ->fill('#phoneWizard', $this->family->phone);

        return $this;
    }

    public function uploadProof(): self
    {
        $this->attachProof()->browser->clickButton('Continuer')->see('Demande anonyme');

        return $this;
    }

    public function attachProof(): self
    {
        $this->browser->see('prouvant votre adresse')
            ->attach('#proofOfHabitationWizard', realpath(self::PROOF_FILE));

        return $this;
    }

    public function chooseAnonymous(bool $anonymous): self
    {
        $this->browser->clickButton($anonymous ? 'Oui, masquer les prénoms' : 'Non, afficher les prénoms')
            ->see('Enfant 1');

        return $this;
    }

    /**
     * Fill every child of the family, one step per child, up to the summary.
     */
    public function fillChildren(): self
    {
        $children = $this->family->children;

        foreach ($children as $index => $child) {
            $this->fillChild($index, $child);

            if ($index < count($children) - 1) {
                $this->browser->clickButton('Ajouter un autre enfant')->see('Enfant '.($index + 2));
            }
        }

        $this->browser->clickButton('Valider et voir le résumé')->see('Résumé');

        return $this;
    }

    public function fillChild(int $index, TestChild $child): self
    {
        $field = fn (string $name, string $modifiers = ''): string => BrowserSession::model("children.{$index}.{$name}", $modifiers);

        $this->browser
            ->fill($field('first_name'), $child->firstName)
            ->select($field('gender'), $child->gender)
            ->fill($field('birth_year'), $child->birthYear)
            ->fill($field('gift', 'live'), $child->gift);

        if ($child->shoeSize !== null) {
            $this->browser->see('Pointure')->fill($field('shoe_size'), $child->shoeSize);
        }

        if ($child->height !== null) {
            $this->browser->see('Taille (cm)')->fill($field('height'), $child->height);
        }

        return $this;
    }

    public function submit(): self
    {
        $this->browser->clickButton('Envoyer ma demande')->see('Demande enregistrée');

        return $this;
    }

    /**
     * Go through every step of the existing request (opened from a link), applying the given changes,
     * and save it.
     *
     * @param  array<string, string>  $familyChanges  field id (e.g. "#phoneWizard") => value
     * @param  array<int, array<string, string>>  $childChanges  child index => [field => value]
     */
    public function modifyRequest(array $familyChanges = [], array $childChanges = []): self
    {
        $this->browser->see('Modifier votre demande')->see('Informations de la famille');

        foreach ($familyChanges as $field => $value) {
            $this->browser->fill($field, $value);
        }

        $this->browser->clickButton('Continuer')
            ->see('Un justificatif existe déjà')
            ->clickButton('Continuer');

        $this->chooseAnonymous($this->family->anonymous);

        $count = count($this->family->children);
        for ($index = 0; $index < $count; $index++) {
            $this->browser->see('Enfant '.($index + 1));

            foreach ($childChanges[$index] ?? [] as $field => $value) {
                $this->browser->fill(BrowserSession::model("children.{$index}.{$field}", $field === 'gift' ? 'live' : ''), $value);
            }

            $this->browser->clickButton($index < $count - 1 ? 'Enfant suivant' : 'Valider et voir le résumé');
        }

        $this->browser->see('Résumé')
            ->clickButton('Enregistrer les modifications')
            ->see('Demande modifiée');

        return $this;
    }
}
