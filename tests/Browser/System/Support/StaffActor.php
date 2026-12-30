<?php

namespace Tests\Browser\System\Support;

use App\Models\Child;
use App\Models\Role;
use App\Models\User;
use Laravel\Fortify\Actions\EnableTwoFactorAuthentication;

/**
 * A staff member using the admin console in its own browser tab.
 */
final class StaffActor
{
    private function __construct(public readonly BrowserSession $browser)
    {
        //
    }

    /**
     * Log in through the login form with the test admin (every role).
     */
    public static function admin(): self
    {
        return self::login(config('system_tests.admin.email'), config('system_tests.admin.password'));
    }

    /**
     * Staff account of the test domain with the given roles (removed by the cleanup).
     *
     * @param  array<int, string>  $roles  Role constants
     * @param  ?string  $name  Name shown on the pages, "Test {key}" by default
     */
    public static function withRoles(string $key, array $roles, ?string $name = null): self
    {
        $email = $key.'@'.config('system_tests.email_domain');
        $password = 'Mot-de-passe-'.$key;

        $user = User::firstOrCreate(['email' => $email], ['name' => $name ?? 'Test '.$key, 'password' => $password]);
        $user->roles()->sync(Role::whereIn('name', $roles)->pluck('id'));

        return self::login($email, $password);
    }

    /**
     * Log in, with a recovery code for the roles that need a second factor (an authenticator code works only
     * once, two logins within 30 seconds would fail). Their 2FA is enabled here when missing.
     */
    public static function login(string $email, string $password): self
    {
        $user = User::where('email', $email)->sole();
        $recoveryCode = $user->requiresSecondFactor() ? self::recoveryCode($user) : null;

        $browser = self::submitPassword($email, $password);

        if ($recoveryCode !== null) {
            $browser->click('utiliser un code de secours')
                ->fill('[name="recovery_code"]', $recoveryCode)
                ->clickButton('Continuer');
        }

        $browser->see('Bienvenue sur');

        return new self($browser);
    }

    /**
     * Fill in the login form only: what comes next depends on the account.
     */
    public static function submitPassword(string $email, string $password): BrowserSession
    {
        return BrowserSession::open('/login')
            ->fill('[name="email"]', $email)
            ->fill('[name="password"]', $password)
            ->click('@login-button');
    }

    private static function recoveryCode(User $user): string
    {
        if (! $user->hasEnabledTwoFactorAuthentication()) {
            app(EnableTwoFactorAuthentication::class)($user);
            $user->forceFill(['two_factor_confirmed_at' => now()])->save();
        }

        return $user->recoveryCodes()[0];
    }

    public function open(string $path, string $expectedText): self
    {
        $this->browser->go($path)->see($expectedText);

        return $this;
    }

    /**
     * FamilyValidation: validate the family shown first in the queue (expected to be $family).
     */
    public function validateFamily(TestFamily $family): self
    {
        $this->open('/admin/validation-familles', 'Validation des familles')
            ->browser->see($family->lastName)
            ->clickButton('Valider la famille')
            ->dontSee($family->email);

        return $this;
    }

    /**
     * FamilyValidation: correction request (temporary) or final refusal with a comment.
     */
    public function rejectFamily(TestFamily $family, string $comment, bool $final = false): self
    {
        return $this->fillFamilyRejection($family, $comment, $final)->confirmFamilyRejection($family);
    }

    /**
     * FamilyValidation: open the correction request / final refusal window and write the comment, without confirming.
     */
    public function fillFamilyRejection(TestFamily $family, string $comment, bool $final = false): self
    {
        $this->open('/admin/validation-familles', 'Validation des familles')
            ->browser->see($family->lastName)
            ->clickButton($final ? 'Refuser définitivement' : 'Demander correction')
            ->see($final ? 'Refus définitif' : 'Demande de correction')
            ->fill(BrowserSession::model('rejectionComment'), $comment);

        return $this;
    }

    public function confirmFamilyRejection(TestFamily $family): self
    {
        $this->browser->clickButton('Confirmer')->dontSee($family->email);

        return $this;
    }

    /**
     * Validation: decide the pending children of the family (child first name => validated | correction | rejected).
     * Children not listed stay pending.
     *
     * @param  array<string, string>  $decisions
     * @param  array<string, string>  $comments  child first name => comment (correction / refusal)
     */
    public function decideChildren(TestFamily $family, array $decisions, array $comments = []): self
    {
        return $this->chooseChildDecisions($family, $decisions, $comments)->submitChildDecisions($family);
    }

    public function submitChildDecisions(TestFamily $family): self
    {
        $this->browser->clickButton('Soumettre la validation')->dontSee($family->email);

        return $this;
    }

    /**
     * Validation: open the page and choose the decisions of the family's children, without submitting them.
     *
     * @param  array<string, string>  $decisions  child first name => validated | correction | rejected
     * @param  array<string, string>  $comments  child first name => comment (correction / refusal)
     */
    public function chooseChildDecisions(TestFamily $family, array $decisions, array $comments = []): self
    {
        $this->open('/admin/validation', 'Validation des demandes')->browser->see($family->lastName);

        $children = $family->request()->children->keyBy('first_name');

        foreach ($decisions as $firstName => $decision) {
            $child = $children[$firstName];
            $this->browser->click(sprintf('input[type="radio"]%s[value="%s"]', BrowserSession::model("childDecisions.{$child->id}", 'live'), $decision));

            if (isset($comments[$firstName])) {
                $this->browser->fill(BrowserSession::model("childComments.{$child->id}"), $comments[$firstName]);
            }
        }

        return $this;
    }

    public function validateAllChildren(TestFamily $family): self
    {
        $decisions = collect($family->children)->mapWithKeys(fn (TestChild $child): array => [$child->firstName => 'validated'])->all();

        return $this->decideChildren($family, $decisions);
    }

    /**
     * LabelGeneration: print the cards of every validated child.
     */
    public function printLabels(int $expectedChildren): self
    {
        $this->open('/admin/cartes', 'Génération des cartes')
            ->browser->see("{$expectedChildren} enfant(s) validé(s)")
            ->clickAndConfirm('Générer le PDF des cartes')
            ->see("PDF généré pour {$expectedChildren} enfant(s)");

        return $this;
    }

    /**
     * GiftReception: mark the printed children of the family as received, using its family number.
     */
    public function receiveGifts(TestFamily $family): self
    {
        $this->openReception($family);

        foreach ($family->request()->children->where('status', Child::STATUS_PRINTED) as $child) {
            $this->selectReceivedGift($child)->browser->clickButton('Marquer comme reçu')->settle();
        }

        $this->browser->see('Aucun cadeau imprimé pour cette famille');

        return $this;
    }

    /**
     * GiftReception: open the page and enter the family number.
     */
    public function openReception(TestFamily $family): self
    {
        $number = $family->request()->family_number;

        $this->open('/admin/reception', 'Réception des cadeaux')
            ->browser->fill(BrowserSession::model('familyNumber', 'live.debounce.300ms'), (string) $number)
            ->see("Famille n°{$number}");

        return $this;
    }

    /**
     * GiftReception: show the details of a printed child of the family entered.
     */
    public function selectReceivedGift(Child $child): self
    {
        $this->browser->click(sprintf('li:has-text("%s")', $child->code))->see('Détails du cadeau');

        return $this;
    }

    /**
     * SeasonManagement: open the creation form and fill it in (pickup of 2 hours in 20 days,
     * 2 families per 30-minute slot), without saving.
     */
    public function fillSeasonForm(string $name): self
    {
        $pickupStart = now()->addDays(20)->setTime(14, 0);

        $this->open('/admin/saisons', 'Gestion des saisons')
            ->browser->clickButton('Nouvelle saison')
            ->fill(BrowserSession::model('name'), $name)
            ->fill(BrowserSession::model('startDate'), now()->toDateString())
            ->fill(BrowserSession::model('endDate'), now()->addDays(30)->toDateString())
            ->fill(BrowserSession::model('modificationDeadline'), now()->addDays(10)->toDateString())
            ->fill(BrowserSession::model('pickupAddress'), TestSeason::PICKUP_ADDRESS)
            ->fill(BrowserSession::model('familyLimitPerSlot'), 2)
            ->fill(BrowserSession::model('slotDurationMinutes'), 30)
            ->fill(BrowserSession::model('responsibleName'), TestSeason::RESPONSIBLE_NAME)
            ->fill(BrowserSession::model('responsiblePhone'), TestSeason::RESPONSIBLE_PHONE)
            ->fill(BrowserSession::model('responsibleEmail'), TestSeason::RESPONSIBLE_EMAIL)
            ->clickButton('Ajouter une plage')
            ->fill(BrowserSession::model('pickupEntries.0.start_datetime'), $pickupStart->format('Y-m-d\TH:i'))
            ->fill(BrowserSession::model('pickupEntries.0.end_datetime'), $pickupStart->copy()->addHours(2)->format('Y-m-d\TH:i'));

        return $this;
    }

    public function saveNewSeason(string $name): self
    {
        $this->browser->clickButton('Créer')->see('Saison créée avec succès')->see($name);

        return $this;
    }

    /**
     * SendConfirmations: open the page and expand its header (collapsed by default) holding the action buttons.
     */
    public function openConfirmationActions(): self
    {
        $this->open('/admin/convocations', 'Convocations')
            ->browser->clickButton('Convocations')
            ->see('famille(s) avec cadeaux prêts');

        return $this;
    }

    /**
     * SendConfirmations: assign the pickup slots and send the confirmation emails.
     */
    public function sendConfirmations(int $expectedFamilies): self
    {
        $this->openConfirmationActions()
            ->browser->see("{$expectedFamilies} famille(s) avec cadeaux prêts")
            ->clickAndConfirm('Envoyer les e-mails')
            ->see("{$expectedFamilies} e-mail(s) envoyé(s) avec succès");

        return $this;
    }

    /**
     * GiftDelivery: give the received gifts of the family (one by one or all at once).
     */
    public function deliverGifts(TestFamily $family, bool $allAtOnce = true): self
    {
        $this->openDelivery($family);

        $received = $family->request()->children->where('status', Child::STATUS_RECEIVED);

        if ($allAtOnce && $received->count() > 1) {
            $this->browser->clickAndConfirm('Tout remettre');
        } else {
            for ($remaining = $received->count(); $remaining > 0; $remaining--) {
                $this->browser->click('internal:role=button[name="Remis"i] >> nth=0');
            }
        }

        $this->browser->see('Aucun cadeau à remettre pour cette famille');

        return $this;
    }

    /**
     * GiftDelivery: search the family by name and show its gifts.
     */
    public function openDelivery(TestFamily $family): self
    {
        $this->open('/admin/remise', 'Remise des cadeaux')
            ->browser->fill(BrowserSession::model('searchName', 'live.debounce.300ms'), $family->lastName)
            ->click(sprintf('li:has-text("%s")', $family->lastName))
            ->see('enfant(s) à remettre');

        return $this;
    }

    /**
     * Request status of the family, read again from the database.
     */
    public static function requestStatus(TestFamily $family): ?string
    {
        return $family->request()?->status;
    }

    /**
     * @return array<string, string> child first name => status
     */
    public static function childStatuses(TestFamily $family): array
    {
        return $family->request()?->children->pluck('status', 'first_name')->all() ?? [];
    }
}
