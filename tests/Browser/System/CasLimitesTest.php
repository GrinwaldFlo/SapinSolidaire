<?php

use App\Models\AdminActionLog;
use App\Models\Child;
use App\Models\EmailToken;
use App\Models\Family;
use App\Models\FamilyDuplicateDismissal;
use App\Models\GeneratedPdf;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use PragmaRX\Google2FA\Google2FA;
use Tests\Browser\System\Support\BrowserSession;
use Tests\Browser\System\Support\FamilyActor;
use Tests\Browser\System\Support\Mailbox;
use Tests\Browser\System\Support\Scenario;
use Tests\Browser\System\Support\StaffActor;
use Tests\Browser\System\Support\TestChild;
use Tests\Browser\System\Support\TestFamily;
use Tests\Browser\System\Support\TestSeason;
use Tests\Browser\System\Support\TestSettings;
use Tests\Browser\System\Support\TimeMachine;

/*
| Cas particuliers et limites : chaque test prépare sa propre saison de test.
| Les étapes qui ne sont pas l'objet du test peuvent être préparées directement en base (noté dans le rapport).
*/

const EDGE_CASES_GROUP = 'Cas particuliers et limites';

beforeEach(function () {
    TestSettings::applyBaseline();
    // A family may ask a second link within a scenario: short per-email delay (except in LIM-04)
    config(['mail.rate_limit_seconds' => 1]);
});

it('LIM-01 : correction demandée pour une famille, puis corrigée et revalidée', function () {
    $scenario = Scenario::start('LIM-01', 'Correction demandée pour une famille',
        'Le validateur demande une correction : la famille reçoit le motif et son lien (le même, encore valable), corrige son téléphone, '
        .'la demande revient dans la file de validation et est validée.', EDGE_CASES_GROUP);
    $family = TestFamily::make('lim01-correction', 'Carla', 'Sapintest-Correction', [TestChild::girl('Mia', 6, 'Puzzle')]);
    $comment = 'Le numéro de téléphone ne répond pas, merci de le vérifier.';

    $scenario->step('Saison ouverte et famille inscrite par le formulaire', ['EXI-FOR-11'], function () use ($family) {
        TestSeason::createActive('LIM-01');
        (new FamilyActor($family))->register();
    });

    $admin = $scenario->step('Le validateur demande une correction avec un motif', ['EXI-VAF-03'], function () use ($family, $comment) {
        $admin = StaffActor::admin()->rejectFamily($family, $comment);
        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_REJECTED)
            ->and($family->request()->rejection_comment)->toBe($comment);

        return $admin;
    });

    $scenario->step("La famille reçoit l'e-mail de correction avec le motif et le même lien, valable 4 jours à partir de l'envoi", ['EXI-MAI-02', 'EXI-LIE-03', 'EXI-MAI-06'], function () use ($family, $comment) {
        $mail = Mailbox::latestFor($family->email, 'nécessite une correction')->assertContains('Motif', $comment);
        $firstLink = Mailbox::for($family->email)->first()->formLink();

        expect($mail->formLink())->toBe($firstLink)
            ->and(EmailToken::where('email', $family->email)->sole()->expires_at->greaterThan(now()->addDays(EmailToken::VALIDITY_DAYS)->subMinute()))->toBeTrue();
    });

    $scenario->step('La famille ouvre le lien, retrouve sa demande et corrige son téléphone', ['EXI-FOR-01', 'EXI-FOR-12'], function () use ($family) {
        (new FamilyActor($family))->openLinkFromLatestMail()->modifyRequest(['#phoneWizard' => '078 765 43 21']);

        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_PENDING)
            ->and($family->model()->phone)->toBe('+41787654321');
    });

    $scenario->step('La demande corrigée revient dans la file et est validée', ['EXI-VAF-01', 'EXI-VAF-02'], function () use ($admin, $family) {
        $admin->validateFamily($family);
        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_VALIDATED);
    });

    $scenario->finish();
});

it('LIM-02 : décisions différentes par enfant et un seul e-mail de correction', function () {
    $scenario = Scenario::start('LIM-02', 'Validation des cadeaux : valider, corriger et refuser',
        'Pour une famille validée de trois enfants, un cadeau est validé, un autre demande une correction et le troisième est refusé. '
        ."La famille reçoit un seul e-mail, corrige le cadeau concerné ; l'enfant validé garde sa validation et l'enfant refusé n'est plus modifiable.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim02-enfants', 'Denis', 'Sapintest-Enfants', [
        TestChild::girl('Emma', 8, 'Poupée'),
        TestChild::boy('Louis', 11, 'Lego'),
        TestChild::girl('Chloé', 5, 'Ballon de foot'),
    ]);

    $admin = $scenario->step('Saison ouverte, famille validée avec trois enfants en attente', [], function () use ($family) {
        $family->createInDatabase(TestSeason::createActive('LIM-02'), GiftRequest::STATUS_VALIDATED, Child::STATUS_PENDING);

        return StaffActor::admin();
    });

    $scenario->step('Sans décision, la validation ne peut pas être soumise', ['EXI-VAE-02'], function () use ($admin) {
        $admin->open('/admin/validation', 'Validation des demandes')->browser->see('Sapintest-Enfants');
        expect($admin->browser->script('() => document.evaluate("//button[contains(., \'Soumettre la validation\')]", document, null, 9, null).singleNodeValue.disabled'))->toBeTrue();
    });

    $scenario->step('Une correction sans commentaire est refusée', ['EXI-VAE-02'], function () use ($admin, $family) {
        $louis = $family->request()->children->firstWhere('first_name', 'Louis');
        $admin->browser->click(sprintf('input[type="radio"]%s[value="correction"]', BrowserSession::model("childDecisions.{$louis->id}", 'live')))
            ->clickButton('Soumettre la validation')
            ->see('Le commentaire est obligatoire pour un refus ou une demande de correction');
        expect($family->request()->children->firstWhere('first_name', 'Louis')->status)->toBe(Child::STATUS_PENDING);
    });

    $scenario->step('Emma validée, correction pour Louis, refus pour Chloé', ['EXI-VAE-02'], function () use ($admin, $family) {
        $admin->decideChildren($family,
            ['Emma' => 'validated', 'Louis' => 'correction', 'Chloé' => 'rejected'],
            ['Louis' => 'Merci de préciser le modèle de Lego souhaité.', 'Chloé' => 'Un seul ballon par famille cette année.']
        );

        expect(StaffActor::childStatuses($family))->toEqual([
            'Emma' => Child::STATUS_VALIDATED, 'Louis' => Child::STATUS_REJECTED, 'Chloé' => Child::STATUS_REJECTED_FINAL,
        ])->and(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_VALIDATED);
    });

    $scenario->step('Un seul e-mail de correction réunit les deux commentaires', ['EXI-VAE-03', 'EXI-MAI-02'], function () use ($family) {
        expect(Mailbox::for($family->email))->toHaveCount(1);
        Mailbox::latestFor($family->email, 'nécessite une correction')
            ->assertContains("Pour l'enfant Louis", 'modèle de Lego', "Refus pour l'enfant Chloé", 'Un seul ballon');
    });

    $scenario->step("La famille corrige le cadeau de Louis ; Chloé n'est plus modifiable", ['EXI-FOR-12', 'EXI-FOR-13'], function () use ($family) {
        $actor = (new FamilyActor($family))->openLinkFromLatestMail();
        $actor->browser->see('Modifier votre demande');
        $actor->modifyRequest(childChanges: [1 => ['gift' => 'Lego Duplo ferme']]);

        expect(StaffActor::childStatuses($family))->toEqual([
            'Emma' => Child::STATUS_VALIDATED, 'Louis' => Child::STATUS_PENDING, 'Chloé' => Child::STATUS_REJECTED_FINAL,
        ])->and(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_VALIDATED)
            ->and($family->request()->children->firstWhere('first_name', 'Louis')->gift)->toBe('Lego Duplo ferme');
    });

    $scenario->step('Seul Louis revient dans la file de validation des cadeaux', ['EXI-VAE-01'], function () use ($admin) {
        $admin->open('/admin/validation', '1 enfant(s) en attente')->browser->see('Lego Duplo ferme');
    });

    $scenario->finish();
});

it('LIM-03 : refus définitif d\'une famille', function () {
    $scenario = Scenario::start('LIM-03', "Refus définitif d'une famille",
        'Le validateur refuse définitivement une famille : elle reçoit le motif sans lien, est exclue et ne peut plus faire de demande.', EDGE_CASES_GROUP);
    $family = TestFamily::make('lim03-refus', 'Eric', 'Sapintest-Refus', [TestChild::boy('Tom', 9, 'Puzzle'), TestChild::girl('Ana', 4, 'Peluche')]);
    $comment = 'Votre commune ne fait pas partie de notre zone de distribution.';

    $scenario->step('Saison ouverte, famille en attente de validation', [], function () use ($family) {
        $family->createInDatabase(TestSeason::createActive('LIM-03'), GiftRequest::STATUS_PENDING, Child::STATUS_PENDING);
    });

    $scenario->step('Le refus définitif sans commentaire suffisant est refusé', ['EXI-VAF-04'], function () use ($family) {
        StaffActor::admin()->open('/admin/validation-familles', 'Validation des familles')
            ->browser->see($family->lastName)
            ->clickButton('Refuser définitivement')
            ->fill(BrowserSession::model('rejectionComment'), 'Non')
            ->clickButton('Confirmer')
            ->see('Le commentaire doit contenir au moins 10 caractères');
        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_PENDING);
    });

    $scenario->step('Le validateur refuse définitivement : famille exclue, enfants refusés', ['EXI-VAF-04'], function () use ($family, $comment) {
        StaffActor::admin()->rejectFamily($family, $comment, final: true);

        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_REJECTED_FINAL)
            ->and($family->model()->isExcluded())->toBeTrue()
            ->and(array_unique(array_values(StaffActor::childStatuses($family))))->toBe([Child::STATUS_REJECTED_FINAL]);
    });

    $scenario->step("La famille reçoit l'e-mail de refus avec le motif, sans lien vers le formulaire", ['EXI-MAI-03'], function () use ($family, $comment) {
        $mail = Mailbox::latestFor($family->email, 'Information concernant votre demande')->assertContains($comment);
        expect($mail->hasFormLink())->toBeFalse();
    });

    $scenario->step('La famille exclue qui redemande un lien voit « Demande impossible » et le motif', ['EXI-ELI-04'], function () use ($family, $comment) {
        (new FamilyActor($family))->requestAccessLink()->openLinkFromLatestMail()
            ->browser->see('Demande impossible')->see($comment)->dontSee('Conditions');
    });

    $scenario->finish();
});

it('LIM-04 : limites et expiration des liens d\'accès', function () {
    $scenario = Scenario::start('LIM-04', "Limites et expiration des liens d'accès",
        "Une seconde demande immédiate est refusée, une nouvelle demande renvoie le même lien en repoussant son expiration et un lien de plus de 4 jours n'est plus valable.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim04-lien', 'Fanny', 'Sapintest-Lien', [TestChild::girl('Lou', 3, 'Peluche')]);

    $actor = $scenario->step('Saison ouverte, la famille demande un lien', ['EXI-LIE-01'], function () use ($family) {
        TestSeason::createActive('LIM-04');
        config(['mail.rate_limit_seconds' => 60]);

        return (new FamilyActor($family))->requestAccessLink();
    });

    $scenario->step('Une seconde demande immédiate pour la même adresse est refusée', ['EXI-LIE-04'], function () use ($family) {
        BrowserSession::open('/')
            ->fill('#email', $family->email)
            ->clickButton("Recevoir le lien d'accès")
            ->see('Veuillez attendre');
        expect(Mailbox::countFor($family->email))->toBe(1);
    });

    $scenario->step('Plus tard, une nouvelle demande renvoie le même lien, valable 4 jours à partir de cette demande', ['EXI-LIE-03'], function () use ($family, $actor) {
        $firstLink = Mailbox::latestFor($family->email)->formLink();
        config(['mail.rate_limit_seconds' => 1]);
        RateLimiter::clear('email-request:'.$family->email);

        $actor->requestAccessLink();
        expect(Mailbox::countFor($family->email))->toBe(2)
            ->and(Mailbox::latestFor($family->email)->formLink())->toBe($firstLink)
            ->and(EmailToken::where('email', $family->email)->sole()->expires_at->greaterThan(now()->addDays(EmailToken::VALIDITY_DAYS)->subMinute()))->toBeTrue();
        BrowserSession::open($firstLink)->see('Conditions');
    });

    $scenario->step('Temps simulé : après 4 jours, le lien est expiré', ['EXI-LIE-02'], function () use ($family) {
        TimeMachine::expireAccessLinks($family->email);
        BrowserSession::open(Mailbox::latestFor($family->email)->formLink())
            ->see('Lien invalide ou expiré')
            ->see('Les liens expirent 4 jours après la dernière demande');
    });

    $scenario->finish();
});

it('LIM-05 : contrôles du formulaire de demande', function () {
    $scenario = Scenario::start('LIM-05', 'Contrôles du formulaire de demande',
        'Commune non choisie, téléphone et adresse invalides, justificatif manquant, enfant trop âgé, cadeau interdit, '
        .'pointure manquante et enfant en double sont refusés avec un message ; la demande corrigée est acceptée.', EDGE_CASES_GROUP);
    $family = TestFamily::make('lim05-controles', 'Gina', 'Sapintest-Controles', []);
    $actor = new FamilyActor($family);
    $child = fn (string $field, string $modifiers = '') => BrowserSession::model("children.0.{$field}", $modifiers);

    $scenario->step('La commune doit être choisie dans la liste des communes autorisées', ['EXI-ELI-01', 'EXI-ELI-02'], function () use ($actor) {
        TestSeason::createActive('LIM-05');
        $actor->requestAccessLink()->openLinkFromLatestMail();
        $actor->browser->clickButton("J'ai compris")->clickButton('Je confirme')
            ->see('Zone géographique')->see('Yverdon-les-Bains')
            ->clickButton('Je confirme')
            ->see('Veuillez sélectionner une commune');
        expect($actor->browser->script('() => Array.from(document.querySelectorAll("select option")).map((option) => option.value).filter(Boolean)'))
            ->toBe(TestSettings::ALLOWED_CITIES);
        $actor->browser->select(BrowserSession::model('selectedCity'), 'Yverdon-les-Bains')->clickButton('Je confirme')
            ->see('Informations de la famille');
    });

    $scenario->step('Champs vides, téléphone invalide et adresse inconnue de la Poste sont refusés', ['EXI-FOR-02', 'EXI-FOR-03', 'EXI-FOR-04'], function () use ($actor, $family) {
        $actor->browser->clickButton('Continuer')
            ->see('Le prénom est obligatoire')
            ->see('Le numéro de téléphone est obligatoire')
            ->fill('#firstNameWizard', $family->firstName)
            ->fill('#lastNameWizard', $family->lastName)
            ->fill('#streetNameWizard', 'Rue Inexistante Xyz')
            ->fill('#houseNoWizard', '99')
            ->fill('#postalCodeWizard', '1400')
            ->fill('#phoneWizard', '123')
            ->clickButton('Continuer')
            ->see("Le numéro de téléphone n'est pas valide")
            ->see('Adresse invalide, merci de la contrôler');
    });

    $scenario->step('Avec une adresse et un téléphone corrects, la famille passe au justificatif', ['EXI-FOR-03', 'EXI-FOR-04'], function () use ($actor, $family) {
        $actor->browser->fill('#streetNameWizard', $family->streetName)
            ->fill('#houseNoWizard', $family->houseNo)
            ->fill('#phoneWizard', $family->phone)
            ->clickButton('Continuer')
            ->see('prouvant votre adresse');
    });

    $scenario->step('Le justificatif est obligatoire', ['EXI-FOR-05'], function () use ($actor) {
        $actor->browser->clickButton('Continuer')->see('Le justificatif de domicile est obligatoire');
        $actor->uploadProof()->chooseAnonymous(false);
    });

    $scenario->step('Un enfant trop âgé et un cadeau interdit sont refusés ; taille et pointure ne sont pas demandées pour ce cadeau', ['EXI-FOR-06', 'EXI-FOR-07', 'EXI-FOR-08'], function () use ($actor, $child) {
        $actor->browser->fill($child('first_name'), 'Sam')
            ->select($child('gender'), Child::GENDER_BOY)
            ->fill($child('birth_year'), (int) now()->format('Y') - TestSettings::MAX_CHILD_AGE - 2)
            ->see('au maximum '.TestSettings::MAX_CHILD_AGE.' ans')
            ->fill($child('birth_year'), (int) now()->format('Y') - 8)
            ->fill($child('gift', 'live'), 'Bon cadeau Manor')
            ->see("Ce type de cadeau n'est pas autorisé")
            ->dontSee('Pointure')
            ->dontSee('Taille (cm)');

        // The button stays clickable: the server refuses the step and keeps the child on screen
        $actor->browser->clickButton('Valider et voir le résumé')
            ->see("Ce type de cadeau n'est pas autorisé")
            ->dontSee('Résumé');
    });

    $scenario->step('Des baskets demandent la pointure (mot-clé sans tenir compte des majuscules)', ['EXI-FOR-07'], function () use ($actor, $child) {
        $actor->browser->fill($child('gift', 'live'), 'BASKETS de sport')->see('Pointure')
            ->clickButton('Valider et voir le résumé')
            ->see('La pointure est obligatoire pour les chaussures.')
            ->dontSee('Résumé');
        $actor->browser->fill($child('shoe_size'), '33')
            ->dontSee('La pointure est obligatoire pour les chaussures.');
    });

    $scenario->step('Un second enfant identique est signalé comme doublon', ['EXI-FOR-06'], function () use ($actor) {
        $actor->browser->clickButton('Ajouter un autre enfant')->see('Enfant 2');
        $actor->fillChild(1, TestChild::boy('Sam', 8, 'Puzzle'));
        $actor->browser->see('Cet enfant semble être un doublon');
    });

    $scenario->step('Après correction, la demande est envoyée', ['EXI-FOR-11'], function () use ($actor, $family) {
        $actor->browser->fill(BrowserSession::model('children.1.first_name'), 'Sami')
            ->clickButton('Valider et voir le résumé')
            ->see('Résumé')->see('BASKETS de sport')->see('Pointure : 33');
        $actor->submit();
        expect($family->request()->children)->toHaveCount(2);
    });

    $scenario->finish();
});

it('LIM-06 : date limite dépassée, la demande reste consultable', function () {
    $scenario = Scenario::start('LIM-06', 'Date limite de modification dépassée',
        "Après la date limite, l'accueil ne propose plus de lien et une famille inscrite voit sa demande sans pouvoir la modifier.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim06-delai', 'Hélène', 'Sapintest-Delai', [TestChild::girl('Zoé', 10, 'Puzzle')]);

    $scenario->step('Saison ouverte et famille inscrite', [], function () use ($family) {
        TestSeason::createActive('LIM-06');
        (new FamilyActor($family))->register();
    });

    $scenario->step("Temps simulé : la date limite est passée, l'accueil ne propose plus de lien", ['EXI-SAI-06'], function () {
        TimeMachine::closeRegistrations(Season::getActive());
        BrowserSession::open('/')->see('Inscriptions closes')->see('date limite')->dontSee("Recevoir le lien d'accès");
    });

    $scenario->step('La famille rouvre son lien encore valable : demande en lecture seule', ['EXI-SAI-06', 'EXI-FOR-01'], function () use ($family) {
        BrowserSession::open(Mailbox::latestFor($family->email)->formLink())
            ->see('Modification impossible')
            ->see('Résumé de votre demande')
            ->see('Zoé - Puzzle')
            ->dontSee('Enregistrer les modifications');
    });

    $scenario->finish();
});

it('LIM-07 : inscriptions bloquées par l\'administrateur', function () {
    $scenario = Scenario::start('LIM-07', "Inscriptions bloquées par l'administrateur",
        "L'administrateur bloque les inscriptions depuis les paramètres : une nouvelle famille ne peut plus s'inscrire et voit le motif.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim07-bloque', 'Igor', 'Sapintest-Bloque', [TestChild::boy('Léo', 6, 'Lego')]);

    $scenario->step("L'administrateur coche « Bloquer les inscriptions » dans les paramètres", ['EXI-PAR-01', 'EXI-SAI-07'], function () {
        TestSeason::createActive('LIM-07');
        StaffActor::admin()->open('/admin/parametres', 'Bloquer les inscriptions')
            ->browser->check(BrowserSession::model('registrationBlocked'))
            ->clickButton('Enregistrer les paramètres')
            ->see('Tableau de bord');
        expect(Setting::isRegistrationBlocked())->toBeTrue();
        Scenario::current()->note("Constat : après l'enregistrement, l'application redirige vers le tableau de bord, qui n'affiche pas le message « Paramètres enregistrés avec succès ».");
    });

    $scenario->step("L'accueil affiche le motif du blocage", ['EXI-SAI-07'], function () {
        BrowserSession::open('/')->see('Inscriptions closes')->see('Les inscriptions sont momentanément fermées');
    });

    $scenario->step('Une nouvelle famille ne peut plus faire de demande', ['EXI-SAI-07'], function () use ($family) {
        (new FamilyActor($family))->requestAccessLink()->openLinkFromLatestMail()
            ->browser->see('Inscriptions closes')->see("Il n'est plus possible de faire une nouvelle demande");
        expect($family->model())->toBeNull();
    });

    $scenario->finish();
});

it('LIM-08 : nombre maximum de cadeaux atteint', function () {
    $scenario = Scenario::start('LIM-08', 'Nombre maximum de cadeaux de la saison atteint',
        'La saison est limitée à 2 cadeaux : une fois atteints, une nouvelle famille est bloquée et la famille inscrite ne peut plus ajouter d\'enfant.', EDGE_CASES_GROUP);
    $registered = TestFamily::make('lim08-inscrite', 'Julie', 'Sapintest-Limite', [TestChild::girl('Nina', 7, 'Peluche'), TestChild::boy('Paul', 9, 'Puzzle')]);
    $newcomer = TestFamily::make('lim08-nouvelle', 'Karim', 'Sapintest-Nouvelle', [TestChild::boy('Adam', 5, 'Lego')]);

    $scenario->step('Saison limitée à 2 cadeaux, une famille inscrite avec 2 enfants', [], function () use ($registered) {
        $season = TestSeason::createActive('LIM-08', ['max_gifts' => 2]);
        (new FamilyActor($registered))->register();
        expect($season->fresh()->hasReachedMaxGifts())->toBeTrue();
    });

    $scenario->step('Une nouvelle famille est bloquée', ['EXI-SAI-08'], function () use ($newcomer) {
        BrowserSession::open('/')->see('Inscriptions closes')->see('nombre maximum de cadeaux');
        (new FamilyActor($newcomer))->requestAccessLink()->openLinkFromLatestMail()
            ->browser->see("Il n'est plus possible de faire une nouvelle demande");
    });

    $scenario->step("La famille inscrite peut modifier sa demande mais pas ajouter d'enfant", ['EXI-SAI-08', 'EXI-FOR-12'], function () use ($registered) {
        $actor = (new FamilyActor($registered))->requestAccessLink()->openLinkFromLatestMail();
        $actor->browser->see('Nombre maximum de cadeaux atteint')->clickButton('Continuer')->clickButton('Continuer');
        $actor->chooseAnonymous(false);
        $actor->browser->clickButton('Enfant suivant')->see('Enfant 2')->dontSee('Ajouter un autre enfant');
    });

    $scenario->finish();
});

it('LIM-09 : saison pas encore ouverte', function () {
    $scenario = Scenario::start('LIM-09', 'Saison pas encore ouverte',
        "Une saison qui commence dans 5 jours : l'accueil annonce la date d'ouverture et ne propose pas de lien.", EDGE_CASES_GROUP);

    $scenario->step("Temps simulé : la saison commence dans 5 jours, l'accueil annonce la date d'ouverture", ['EXI-SAI-04'], function () {
        $season = TestSeason::createActive('LIM-09');
        TimeMachine::startInFuture($season, 5);

        BrowserSession::open('/')
            ->see('Bientôt disponible')
            ->see($season->fresh()->start_date->format('d/m/Y'))
            ->dontSee("Recevoir le lien d'accès");
    });

    $scenario->finish();
});

it('LIM-10 : limite d\'années consécutives', function () {
    $scenario = Scenario::start('LIM-10', "Limite d'années consécutives",
        'Avec une limite de 3 ans, une famille ayant reçu des cadeaux les deux années précédentes ne peut pas faire de demande ; '
        .'une famille refusée une de ces années le peut.', EDGE_CASES_GROUP);
    $regular = TestFamily::make('lim10-habituee', 'Laure', 'Sapintest-Habituee', [TestChild::girl('Rose', 7, 'Puzzle')]);
    $refusedOnce = TestFamily::make('lim10-refusee', 'Marc', 'Sapintest-Refusee-Une-Fois', [TestChild::boy('Yann', 7, 'Puzzle')], address: 1);

    $scenario->step('Deux saisons passées : une famille validée les deux années, une autre refusée la dernière année', [], function () use ($regular, $refusedOnce) {
        $year = (int) now()->format('Y');
        $active = TestSeason::createActive('LIM-10');
        $previous = TestSeason::createPast($year - 1);
        $beforePrevious = TestSeason::createPast($year - 2);

        $regular->createInDatabase($beforePrevious, GiftRequest::STATUS_VALIDATED, Child::STATUS_GIVEN);
        $regular->createInDatabase($previous, GiftRequest::STATUS_VALIDATED, Child::STATUS_GIVEN);
        $refusedOnce->createInDatabase($beforePrevious, GiftRequest::STATUS_VALIDATED, Child::STATUS_GIVEN);
        $refusedOnce->createInDatabase($previous, GiftRequest::STATUS_REJECTED_FINAL, Child::STATUS_REJECTED_FINAL);
        Family::where('email', $refusedOnce->email)->update(['excluded_at' => null, 'exclusion_reason' => null]);

        expect(Season::getActive()->id)->toBe($active->id);
    });

    $scenario->step('La famille venue les deux années précédentes voit « Pas de demande cette année »', ['EXI-ELI-03'], function () use ($regular) {
        $year = (int) now()->format('Y');
        (new FamilyActor($regular))->requestAccessLink()->openLinkFromLatestMail()
            ->browser->see('Pas de demande cette année')->see((string) ($year - 2))->dontSee('Formulaire');
    });

    $scenario->step("La famille refusée l'an dernier peut faire sa demande", ['EXI-ELI-03'], function () use ($refusedOnce) {
        (new FamilyActor($refusedOnce))->requestAccessLink()->openLinkFromLatestMail()
            ->browser->see('Conditions')->see("Nombre d'années consécutives");
    });

    $scenario->step("L'administrateur invite à la nouvelle saison la famille qui peut recevoir un cadeau, pas l'autre", ['EXI-RLC-03'], function () use ($regular, $refusedOnce) {
        $admin = StaffActor::admin();
        $admin->open('/admin/relances?tab=new-season', $regular->lastName)
            ->browser->see("Limite d'années consécutives atteinte")
            ->check(sprintf('input[value="%s"]', $refusedOnce->model()->id))
            ->clickAndConfirm("Envoyer l'invitation")
            ->see('Invitation envoyée à 1 famille(s)');
        expect($admin->browser->script(sprintf('() => document.querySelector(\'input[value="%s"]\').disabled', $regular->model()->id)))->toBeTrue();

        $mail = Mailbox::latestFor($refusedOnce->email, 'Les inscriptions sont ouvertes')->assertContains('4 jours');
        BrowserSession::open($mail->formLink())->see('Conditions');
    });

    $scenario->finish();
});

it('LIM-11 : réimpression des cartes et retour arrière de la distribution', function () {
    $scenario = Scenario::start('LIM-11', 'Réimpression des cartes et retour arrière',
        "Les cartes réinitialisées puis réimprimées gardent leur code et l'e-mail « demande complète » n'est pas renvoyé ; "
        ."un cadeau reçu par erreur est remis à « Imprimé » par l'administrateur depuis le suivi.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim11-cartes', 'Nadia', 'Sapintest-Cartes', [TestChild::girl('Ines', 6, 'Peluche'), TestChild::boy('Hugo', 10, 'Vélo', height: 145)]);
    $other = TestFamily::make('lim11-autre', 'Olivier', 'Sapintest-Autre', [TestChild::boy('Max', 4, 'Puzzle')], address: 1);

    $admin = $scenario->step('Saison ouverte avec deux familles validées et leurs enfants validés', [], function () use ($family, $other) {
        $season = TestSeason::createActive('LIM-11');
        $family->createInDatabase($season, GiftRequest::STATUS_VALIDATED, Child::STATUS_VALIDATED);
        $other->createInDatabase($season, GiftRequest::STATUS_VALIDATED, Child::STATUS_VALIDATED);

        return StaffActor::admin();
    });

    $codes = $scenario->step('Première impression : numéros attribués dans l\'ordre de validation', ['EXI-ETI-01', 'EXI-ETI-02'], function () use ($admin, $family, $other, $scenario) {
        $admin->printLabels(3);
        $codes = $family->request()->children->pluck('code', 'first_name')->all();
        expect($codes)->toEqual(['Ines' => 'T001/1', 'Hugo' => 'T001/2'])
            ->and($other->request()->children->first()->code)->toBe('T002/1');
        $scenario->note('Codes : '.implode(', ', $codes).', '.$other->request()->children->first()->code);

        return $codes;
    });

    $scenario->step('Les cartes sont réinitialisées : les enfants repassent « Validé » en gardant leur code', ['EXI-ETI-06', 'EXI-ETI-03'], function () use ($admin, $family, $codes) {
        $admin->browser->clickAndConfirm('Réinitialiser')->see('Cartes réinitialisées avec succès');
        expect(array_unique(array_values(StaffActor::childStatuses($family))))->toBe([Child::STATUS_VALIDATED])
            ->and($family->request()->children->pluck('code', 'first_name')->all())->toEqual($codes);
    });

    $scenario->step("La réimpression garde les codes et n'envoie pas de second e-mail « demande complète »", ['EXI-ETI-03', 'EXI-ETI-04'], function () use ($admin, $family, $codes) {
        $admin->printLabels(3);
        expect($family->request()->children->pluck('code', 'first_name')->all())->toEqual($codes)
            ->and(Mailbox::for($family->email)->filter(fn ($mail) => str_contains($mail->subject, 'complète')))->toHaveCount(1)
            ->and(GeneratedPdf::where('season_id', Season::getActive()->id)->count())->toBe(2);
    });

    $scenario->step("Ines est réceptionnée, puis l'administrateur annule la réception depuis le suivi", ['EXI-SUI-01', 'EXI-SUI-02'], function () use ($admin, $family) {
        $ines = $family->request()->children->firstWhere('first_name', 'Ines');
        $ines->setStatus(Child::STATUS_RECEIVED);

        $admin->open('/admin/suivi', 'Ines')
            ->browser->clickAndConfirm('Remettre au statut')
            ->settle();

        expect($ines->fresh()->status)->toBe(Child::STATUS_PRINTED)
            ->and(AdminActionLog::where('child_id', $ines->id)->where('action_type', AdminActionLog::ACTION_CHILD_STATUS_REVERTED)->exists())->toBeTrue();
    });

    $scenario->finish();
});

it('LIM-12 : accès aux pages selon les rôles', function () {
    $scenario = Scenario::start('LIM-12', 'Accès aux pages selon les rôles',
        "L'accueil n'accède qu'à la réception et à la remise, le validateur de familles qu'à la validation des familles, "
        ."l'organisateur aux cartes, au suivi, aux confirmations et à la gestion des familles ; un visiteur sans rôle n'accède à aucune page de gestion.", EDGE_CASES_GROUP);

    $scenario->step("Un membre de l'accueil accède à la réception et à la remise", ['EXI-ROL-01', 'EXI-ROL-02', 'EXI-ROL-04'], function () {
        TestSeason::createActive('LIM-12');
        $reception = StaffActor::withRoles('lim12-accueil', [Role::RECEPTION]);
        $reception->open('/admin/reception', 'Réception des cadeaux')
            ->open('/admin/remise', 'Remise des cadeaux');
    });

    $scenario->step("L'accueil n'accède pas à la validation, aux saisons ni aux paramètres", ['EXI-ROL-02'], function () {
        $reception = StaffActor::withRoles('lim12-accueil', [Role::RECEPTION]);
        foreach (['/admin/validation', '/admin/validation-familles', '/admin/saisons', '/admin/parametres', '/admin/cartes'] as $path) {
            $reception->browser->go($path)->see('403')->dontSee('Gestion des saisons');
        }
    });

    $scenario->step('Le validateur de familles valide les familles mais pas les cadeaux', ['EXI-ROL-05'], function () {
        $familyValidator = StaffActor::withRoles('lim12-validateur-familles', [Role::FAMILY_VALIDATOR]);
        $familyValidator->open('/admin/validation-familles', 'Validation des familles');
        foreach (['/admin/validation', '/admin/reception', '/admin/familles'] as $path) {
            $familyValidator->browser->go($path)->see('403');
        }
    });

    $scenario->step("L'organisateur a la vue des familles, des cartes, du suivi et des confirmations, mais pas la réception ni les pages de l'administrateur", ['EXI-ROL-06', 'EXI-ROL-04'], function () {
        $organizer = StaffActor::withRoles('lim12-organisateur', [Role::ORGANIZER]);
        $organizer->open('/admin/familles', 'Gestion des familles')
            ->open('/admin/cartes', 'Génération des cartes')
            ->open('/admin/suivi', 'Suivi des enfants')
            ->open('/admin/convocations', 'Convocations');
        foreach (['/admin/reception', '/admin/remise', '/admin/saisons', '/admin/parametres', '/admin/utilisateurs'] as $path) {
            $organizer->browser->go($path)->see('403');
        }
    });

    $scenario->step("Un visiteur sans rôle est renvoyé vers l'accueil du personnel", ['EXI-ROL-02'], function () {
        $visitor = StaffActor::withRoles('lim12-visiteur', [Role::VISITOR]);
        $visitor->browser->go('/admin/validation')->see('Bienvenue sur')->dontSee('Validation des demandes');
        $visitor->browser->go('/admin/saisons')->see('Bienvenue sur')->dontSee('Gestion des saisons');
    });

    $scenario->finish();
});

it('LIM-13 : créneaux insuffisants et recalcul', function () {
    $scenario = Scenario::start('LIM-13', 'Créneaux de retrait insuffisants',
        "Une seule place de 30 minutes pour deux familles : un avertissement s'affiche ; après ajout d'une plage par l'administrateur, "
        .'le recalcul attribue un créneau à chaque famille.', EDGE_CASES_GROUP);
    $first = TestFamily::make('lim13-premiere', 'Paula', 'Sapintest-Creneau-A', [TestChild::girl('Lisa', 6, 'Puzzle')]);
    $second = TestFamily::make('lim13-seconde', 'Quentin', 'Sapintest-Creneau-B', [TestChild::boy('Enzo', 6, 'Puzzle')], address: 1);

    $admin = $scenario->step('Saison avec une seule place (1 famille, 1 créneau de 30 minutes) et deux familles aux cadeaux reçus', [], function () use ($first, $second) {
        $season = TestSeason::createActive('LIM-13', ['family_limit_per_slot' => 1], pickupMinutes: 30);
        foreach ([$first, $second] as $index => $family) {
            $request = $family->createInDatabase($season, GiftRequest::STATUS_VALIDATED, Child::STATUS_VALIDATED);
            $request->children->each(fn (Child $child) => $child->assignChildNumberAndCode());
            $request->children->each(fn (Child $child) => $child->setStatus(Child::STATUS_RECEIVED));
        }

        return StaffActor::admin();
    });

    $scenario->step('La page des confirmations avertit que les créneaux ne suffisent pas', ['EXI-CON-01', 'EXI-CON-02'], function () use ($admin, $first, $second) {
        $admin->open('/admin/convocations', 'Convocations')
            ->browser->see("Il n'y a pas assez de créneaux")
            ->see('Capacité totale : 1')
            ->see('Non assigné');
        expect(collect([$first->request(), $second->request()])->whereNotNull('slot_start_datetime'))->toHaveCount(1);
    });

    $scenario->step("L'administrateur ajoute une plage et recalcule : chaque famille a son créneau", ['EXI-SAI-01', 'EXI-CON-05', 'EXI-CON-01'], function () use ($admin, $first, $second) {
        $season = Season::getActive();
        $start = $season->pickupSlots()->first()->end_datetime;
        $season->pickupSlots()->create(['start_datetime' => $start, 'end_datetime' => $start->addMinutes(30)]);
        Scenario::current()->note('Plage de retrait de 30 minutes ajoutée à la saison.');

        $admin->openConfirmationActions()
            ->browser->clickAndConfirm('Recalculer les créneaux')
            ->see('Créneaux recalculés : 2 famille(s) assignée(s)')
            ->dontSee("Il n'y a pas assez de créneaux");

        $slots = collect([$first->request(), $second->request()])->map(fn ($request) => $request->slot_start_datetime?->format('H:i'))->sort()->values()->all();
        expect($slots)->toBe(['14:00', '14:30']);
    });

    $scenario->finish();
});

it('LIM-14 : relances des corrections et des liens non utilisés', function () {
    $scenario = Scenario::start('LIM-14', 'Relances',
        "L'administrateur renvoie une demande de correction restée sans réponse, puis relance une adresse qui a demandé un lien sans s'inscrire.", EDGE_CASES_GROUP);
    $refused = TestFamily::make('lim14-correction', 'Rita', 'Sapintest-Relance', [TestChild::girl('Alba', 5, 'Peluche')]);
    $silent = TestFamily::make('lim14-silencieuse', 'Sven', 'Sapintest-Silence', []);
    $comment = 'Merci de joindre un justificatif de domicile lisible.';

    $admin = $scenario->step('Une famille attend une correction depuis plusieurs jours', [], function () use ($refused, $comment) {
        $refused->createInDatabase(TestSeason::createActive('LIM-14'), GiftRequest::STATUS_REJECTED, Child::STATUS_PENDING, $comment);

        return StaffActor::admin();
    });

    $scenario->step("L'administrateur renvoie la demande de correction avec le même motif et un nouveau lien", ['EXI-RLC-01', 'EXI-MAI-02'], function () use ($admin, $refused, $comment) {
        $request = $refused->request();
        $admin->open('/admin/relances', 'Sapintest-Relance')
            ->browser->check(sprintf('input[value="%s"]', $request->id))
            ->clickAndConfirm('Envoyer le rappel')
            ->see('Rappel envoyé à 1 famille(s)');

        $mail = Mailbox::latestFor($refused->email, 'nécessite une correction')->assertContains($comment);
        BrowserSession::open($mail->formLink())->see('Modifier votre demande');
    });

    $scenario->step("Une adresse a demandé un lien sans l'ouvrir : l'administrateur la relance", ['EXI-RLC-02'], function () use ($admin, $silent) {
        BrowserSession::open('/')->fill('#email', $silent->email)->clickButton("Recevoir le lien d'accès")->see('E-mail envoyé');

        $admin->open('/admin/relances?tab=access-links', $silent->email)
            ->browser->check(sprintf('input[value="%s"]', $silent->email))
            ->clickAndConfirm('Envoyer la relance')
            ->see('Relance envoyée à 1 adresse(s)');

        Mailbox::latestFor($silent->email, 'Rappel')->assertContains('4 jours');
        expect(Mailbox::countFor($silent->email))->toBe(2);
    });

    $scenario->step('Relancée il y a moins de 10 minutes, l\'adresse ne peut pas être relancée à nouveau', ['EXI-RLC-02'], function () use ($admin, $silent) {
        $admin->open('/admin/relances?tab=access-links', $silent->email);
        expect($admin->browser->script(sprintf('() => document.querySelector(\'input[value="%s"]\').disabled', $silent->email)))->toBeTrue()
            ->and($admin->browser->script(sprintf('() => document.querySelector(\'input[value="%s"]\').title', $silent->email)))->toContain('moins de 10 minutes');
    });

    $scenario->finish();
});

it('LIM-15 : doublons de familles signalés, ignorés, restaurés et fusionnés', function () {
    $scenario = Scenario::start('LIM-15', 'Doublons de familles',
        "Une famille déjà venue l'an dernier s'inscrit à nouveau avec une autre adresse e-mail : le doublon est signalé à la validation, "
        ."puis l'administrateur l'ignore, le restaure et fusionne les deux familles.", EDGE_CASES_GROUP);
    $existing = TestFamily::make('lim15-existante', 'Sophie', 'Sapintest-Doublon', [TestChild::girl('Léa', 8, 'Puzzle')]);
    $duplicate = TestFamily::make('lim15-doublon', 'Sophie', 'Sapintest-Doublon', [TestChild::girl('Léa', 8, 'Puzzle')]);

    // The scan compares every family of the local database: it may take far longer than the usual wait.
    $scanTimeoutMs = 180000;
    $pairSelector = sprintf('[wire\\:key^="pair-"]:has-text("%s"):has-text("%s")', $existing->email, $duplicate->email);
    $pairCount = fn (StaffActor $admin): int => (int) $admin->browser->script(
        '([first, second]) => Array.from(document.querySelectorAll(\'[wire\\\\:key^="pair-"]\')).filter((card) => card.innerText.includes(first) && card.innerText.includes(second)).length',
        [$existing->email, $duplicate->email],
    );
    $isDismissed = fn (): bool => FamilyDuplicateDismissal::where(function ($query) use ($existing, $duplicate) {
        [$aId, $bId] = FamilyDuplicateDismissal::orderedIds($existing->model()->id, $duplicate->model()->id);
        $query->where('family_a_id', $aId)->where('family_b_id', $bId);
    })->exists();
    $scan = function (StaffActor $admin) use ($scanTimeoutMs): void {
        $admin->open('/admin/doublons', 'Détection de doublons')
            ->browser->clickButton('Analyser les familles')
            ->see('paire(s) suspecte(s) trouvée(s)', $scanTimeoutMs);
    };
    $restore = function (StaffActor $admin) use ($existing): void {
        $admin->browser->click(sprintf('tr:has-text("%s") >> %s', $existing->email, BrowserSession::button('Restaurer')));
    };

    $admin = $scenario->step("Famille venue l'an dernier et nouvelle demande en attente de la même famille avec une autre adresse e-mail", [], function () use ($existing, $duplicate) {
        $active = TestSeason::createActive('LIM-15');
        $existing->createInDatabase(TestSeason::createPast((int) now()->format('Y') - 1), GiftRequest::STATUS_VALIDATED, Child::STATUS_GIVEN);
        $duplicate->createInDatabase($active, GiftRequest::STATUS_PENDING, Child::STATUS_PENDING);

        return StaffActor::admin();
    });

    $scenario->step('La validation des familles signale le doublon potentiel', ['EXI-VAF-05'], function () use ($admin, $duplicate) {
        $admin->open('/admin/validation-familles', 'Validation des familles')
            ->browser->see($duplicate->email)
            ->see('Doublon potentiel détecté')
            ->see("{$duplicate->lastName} {$duplicate->firstName} — score");
    });

    $scenario->step("L'analyse des doublons propose la paire, avec le seuil de 55 %", ['EXI-DOU-01'], function () use ($admin, $scan, $pairCount, $existing, $duplicate) {
        $admin->open('/admin/doublons', 'Seuil de similarité minimum : 55%');
        $scan($admin);
        $admin->browser->see($existing->email)->see($duplicate->email);
        expect($pairCount($admin))->toBe(1);
    });

    $scenario->step("La paire est ignorée et n'est plus proposée lors d'une nouvelle analyse", ['EXI-DOU-02'], function () use ($admin, $scan, $pairCount, $isDismissed, $pairSelector) {
        $admin->browser->click($pairSelector.' >> '.BrowserSession::button('Ignorer'));
        expect($pairCount($admin))->toBe(0)
            ->and($isDismissed())->toBeTrue();

        $scan($admin);
        expect($pairCount($admin))->toBe(0);
    });

    $scenario->step('La paire ignorée est listée puis restaurée : elle est de nouveau proposée', ['EXI-DOU-03'], function () use ($admin, $restore, $pairCount, $isDismissed, $existing, $duplicate) {
        $admin->browser->see('Paires ignorées (')
            ->clickButton('Afficher')
            ->see('Restaurer');
        $admin->browser->see($existing->email)->see($duplicate->email);
        $restore($admin);

        expect($isDismissed())->toBeFalse()
            ->and($pairCount($admin))->toBe(1);
    });

    $scenario->step('La paire est ignorée depuis la fenêtre de fusion, puis restaurée', ['EXI-DOU-02', 'EXI-DOU-03'], function () use ($admin, $restore, $pairCount, $isDismissed, $pairSelector) {
        $admin->browser->click($pairSelector.' >> '.BrowserSession::button('Fusionner…'))
            ->see('Fusionner deux familles')
            ->click('.modal-footer >> '.BrowserSession::button('Ignorer'))
            ->dontSee('Fusionner deux familles');
        expect($pairCount($admin))->toBe(0)
            ->and($isDismissed())->toBeTrue();

        $restore($admin);
        expect($isDismissed())->toBeFalse()
            ->and($pairCount($admin))->toBe(1);
    });

    $scenario->step("Les deux familles sont fusionnées : la nouvelle est conservée et reçoit la demande de l'an dernier", ['EXI-DOU-04'], function () use ($admin, $pairCount, $pairSelector, $existing, $duplicate) {
        $admin->browser->click($pairSelector.' >> '.BrowserSession::button('Fusionner…'))
            ->see('Quelle famille souhaitez-vous conserver ?')
            ->click(sprintf('.modal-panel button:has-text("%s")', $duplicate->email))
            ->clickButton('Fusionner définitivement')
            ->see('Les deux familles ont été fusionnées avec succès.');

        expect($existing->model())->toBeNull()
            ->and($duplicate->model()->giftRequests()->count())->toBe(2)
            ->and($pairCount($admin))->toBe(0);
    });

    $scenario->finish();
});

it('LIM-16 : deux validateurs ne traitent pas la même famille en même temps', function () {
    $scenario = Scenario::start('LIM-16', 'Validation des familles par deux validateurs en même temps',
        'Deux validateurs ouvrent la validation des familles en même temps : chacun reçoit une famille différente. '
        ."Quand il ne reste que la famille réservée par l'autre, le second validateur n'a plus rien à traiter.", EDGE_CASES_GROUP);
    $first = TestFamily::make('lim16-premiere', 'Gilles', 'Sapintest-Premiere', [TestChild::boy('Hugo', 7, 'Trottinette')]);
    $second = TestFamily::make('lim16-seconde', 'Hélène', 'Sapintest-Seconde', [TestChild::girl('Inès', 9, 'Livre')], address: 1);

    $scenario->step('Saison ouverte, deux familles en attente de validation', [], function () use ($first, $second) {
        $season = TestSeason::createActive('LIM-16');
        // The oldest modification comes first in the queue
        $first->createInDatabase($season, GiftRequest::STATUS_PENDING, Child::STATUS_PENDING)
            ->forceFill(['updated_at' => now()->subMinutes(10)])->saveQuietly();
        $second->createInDatabase($season, GiftRequest::STATUS_PENDING, Child::STATUS_PENDING)
            ->forceFill(['updated_at' => now()->subMinutes(5)])->saveQuietly();
    });

    $admin = $scenario->step('Le premier validateur ouvre la validation : la première famille lui est réservée', ['EXI-VAF-01', 'EXI-VAF-06'], function () use ($first, $second) {
        $admin = StaffActor::admin()->open('/admin/validation-familles', '2 famille(s) en attente');
        $admin->browser->see($first->email)->dontSee($second->email);

        return $admin;
    });

    $validator = $scenario->step('Le second validateur ouvre la page en même temps : il reçoit la seconde famille, pas la première', ['EXI-VAF-06'], function () use ($first, $second) {
        $validator = StaffActor::withRoles('lim16-validateur-familles', [Role::FAMILY_VALIDATOR])
            ->open('/admin/validation-familles', '2 famille(s) en attente');
        $validator->browser->see($second->email)->dontSee($first->email);

        return $validator;
    });

    $scenario->step('Le second validateur valide sa famille ; la famille réservée par le premier ne lui est pas présentée', ['EXI-VAF-02', 'EXI-VAF-06'], function () use ($validator, $first, $second) {
        $validator->browser->clickButton('Valider la famille')
            ->see('1 famille(s) en attente')
            ->see('Toutes les familles ont été traitées')
            ->dontSee($first->email);

        expect(StaffActor::requestStatus($second))->toBe(GiftRequest::STATUS_VALIDATED)
            ->and(StaffActor::requestStatus($first))->toBe(GiftRequest::STATUS_PENDING);
    });

    $scenario->step('Le premier validateur valide la famille qui lui était réservée', ['EXI-VAF-02'], function () use ($admin, $first) {
        $admin->browser->see($first->email)->clickButton('Valider la famille')->dontSee($first->email);

        expect(StaffActor::requestStatus($first))->toBe(GiftRequest::STATUS_VALIDATED);
    });

    $scenario->finish();
});

it('LIM-17 : la famille modifie sa demande pendant la validation des cadeaux', function () {
    $scenario = Scenario::start('LIM-17', 'Demande modifiée pendant la validation des cadeaux',
        'Pendant que le validateur décide des cadeaux, la famille modifie son téléphone : la demande repasse en attente de validation de la famille. '
        ."Les décisions du validateur ne sont pas enregistrées et aucun e-mail n'est envoyé ; la demande suit de nouveau le circuit de validation.", EDGE_CASES_GROUP);
    $family = TestFamily::make('lim17-modification', 'Julien', 'Sapintest-Modification', [
        TestChild::boy('Léo', 6, 'Camion de pompiers'),
        TestChild::girl('Zoé', 10, 'Jeu de société'),
    ]);

    $scenario->step('Saison ouverte, famille validée avec deux enfants en attente', [], function () use ($family) {
        $family->createInDatabase(TestSeason::createActive('LIM-17'), GiftRequest::STATUS_VALIDATED, Child::STATUS_PENDING);
    });

    $admin = $scenario->step('Le validateur choisit ses décisions sans les soumettre : Léo validé, correction pour Zoé', ['EXI-VAE-02'], function () use ($family) {
        return StaffActor::admin()->chooseChildDecisions($family,
            ['Léo' => 'validated', 'Zoé' => 'correction'],
            ['Zoé' => 'Merci de préciser le jeu de société souhaité.']
        );
    });

    $scenario->step('Pendant ce temps, la famille modifie son téléphone : la demande repasse en attente', ['EXI-FOR-12'], function () use ($family) {
        (new FamilyActor($family))->requestAccessLink()->openLinkFromLatestMail()
            ->modifyRequest(['#phoneWizard' => '078 765 43 21']);

        expect(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_PENDING);
    });

    $scenario->step('Le validateur soumet : ses décisions ne sont pas enregistrées et il en est averti', ['EXI-VAE-04'], function () use ($admin, $family) {
        $admin->browser->clickButton('Soumettre la validation')
            ->see("La famille a modifié sa demande pendant la validation : vos décisions n'ont pas été enregistrées.")
            ->dontSee($family->email);

        expect(StaffActor::childStatuses($family))->toEqual(['Léo' => Child::STATUS_PENDING, 'Zoé' => Child::STATUS_PENDING])
            ->and(StaffActor::requestStatus($family))->toBe(GiftRequest::STATUS_PENDING)
            ->and($family->request()->children->pluck('rejection_comment')->filter())->toBeEmpty();
    });

    $scenario->step("Aucun e-mail de correction n'est envoyé à la famille", ['EXI-VAE-04'], function () use ($family) {
        expect(Mailbox::for($family->email)->filter(fn ($mail): bool => str_contains($mail->subject, 'nécessite une correction')))->toBeEmpty();
    });

    $scenario->step('La famille est revalidée, puis ses cadeaux sont validés', ['EXI-VAF-02', 'EXI-VAE-01'], function () use ($admin, $family) {
        $admin->validateFamily($family)->validateAllChildren($family);

        expect(StaffActor::childStatuses($family))->toEqual(['Léo' => Child::STATUS_VALIDATED, 'Zoé' => Child::STATUS_VALIDATED]);
    });

    $scenario->finish();
});

it('LIM-18 : site verrouillé entre deux saisons', function () {
    $scenario = Scenario::start('LIM-18', 'Site verrouillé entre deux saisons',
        "Le site est verrouillé alors qu'une saison est encore active : l'accueil invite à revenir plus tard, "
        .'un administrateur déjà connecté perd l\'accès et une famille est renvoyée à l\'accueil. Le site est ensuite rouvert.', EDGE_CASES_GROUP);
    $family = TestFamily::make('lim18-verrou', 'Nora', 'Sapintest-Verrou', [TestChild::girl('Lina', 7, 'Puzzle')]);

    $admin = $scenario->step('Une saison est active et un administrateur est connecté', [], function () {
        TestSeason::createActive('LIM-18');

        return StaffActor::admin()->open('/admin/familles', 'Gestion des familles');
    });

    $scenario->step("Site verrouillé : l'accueil invite à revenir plus tard et ne propose pas de lien", ['EXI-SAI-09'], function () {
        config(['app.site_locked' => true]);

        BrowserSession::open('/')->see('À bientôt')->dontSee("Recevoir le lien d'accès");
    });

    $scenario->step("L'administration et la connexion sont inaccessibles, même pour l'administrateur connecté", ['EXI-SAI-09'], function () use ($admin) {
        foreach (['/admin', '/admin/familles', '/login', '/dashboard', '/settings/profile'] as $path) {
            $admin->browser->go($path)->see('404')->dontSee('Gestion des familles')->dontSee('Se connecter');
        }
    });

    $scenario->step("Le lien d'une famille renvoie à l'accueil", ['EXI-SAI-09'], function () use ($family) {
        $token = EmailToken::createForEmail($family->email);

        BrowserSession::open('/cadeau/'.$token->token)->see('À bientôt');
    });

    $scenario->step("Site rouvert : l'administrateur retrouve l'administration et l'accueil son formulaire", ['EXI-SAI-09'], function () use ($admin) {
        config(['app.site_locked' => false]);

        $admin->open('/admin/familles', 'Gestion des familles');
        BrowserSession::open('/')->see("Recevoir le lien d'accès");
    });

    $scenario->finish();
});

it("LIM-19 : invitation d'un membre de l'équipe", function () {
    $scenario = Scenario::start('LIM-19', "Invitation d'un membre de l'équipe",
        "Aucune inscription publique : l'administrateur invite une personne avec le rôle d'accueil, elle crée son compte depuis l'e-mail "
        .'et accède aux seules pages de son rôle. Le lien ne fonctionne plus ensuite.', EDGE_CASES_GROUP);
    $email = 'lim19-accueil@'.config('system_tests.email_domain');

    $scenario->step("La page d'inscription n'existe pas", ['EXI-ROL-03'], function () {
        BrowserSession::open('/register')->see('404');
    });

    $scenario->step("L'administrateur invite la personne avec le rôle d'accueil", ['EXI-ROL-03'], function () use ($email) {
        TestSeason::createActive('LIM-19');
        StaffActor::admin()->open('/admin/utilisateurs', 'Inviter un utilisateur')
            ->browser->fill('#invitation-email', $email)
            ->check('.checkbox-option input[value="'.Role::RECEPTION.'"]')
            ->clickButton("Envoyer l'invitation")
            ->see("Invitation envoyée à {$email}");
    }, screenshot: false);

    $path = $scenario->step("La personne reçoit l'e-mail et crée son compte", ['EXI-ROL-03'], function () use ($email) {
        $url = collect(Mailbox::latestFor($email, 'Invitation')->links)->first(fn (string $link): bool => str_contains($link, '/invitation/'));
        $path = (string) parse_url($url, PHP_URL_PATH);

        $browser = BrowserSession::open($path);
        $browser->see('Créer votre compte')
            ->fill('[name="name"]', 'Test lim19')
            ->fill('[name="password"]', 'Mot-de-passe-lim19')
            ->fill('[name="password_confirmation"]', 'Mot-de-passe-lim19')
            ->click('@accept-invitation-button')
            ->see('Bienvenue sur');
        $browser->go('/admin/reception')->see('Réception des cadeaux');
        $browser->go('/admin/utilisateurs')->see('403');

        return $path;
    });

    $scenario->step('Le lien déjà utilisé est refusé', ['EXI-ROL-03'], function () use ($path) {
        BrowserSession::open($path)->see('Invitation non valable');
    });

    $scenario->finish();
});

it('LIM-20 : double authentification obligatoire', function () {
    $scenario = Scenario::start('LIM-20', 'Double authentification obligatoire',
        "Un organisateur sans double authentification ne peut qu'en ajouter une ; il active l'application d'authentification et accède au site. "
        .'À la connexion suivante, son mot de passe ne suffit plus.', EDGE_CASES_GROUP);
    $email = 'lim20-organisateur@'.config('system_tests.email_domain');
    $password = 'Mot-de-passe-lim20';

    $browser = $scenario->step('Un organisateur sans double authentification est renvoyé vers son ajout', ['EXI-ROL-10'], function () use ($email, $password) {
        TestSeason::createActive('LIM-20');
        User::create(['name' => 'Test lim20', 'email' => $email, 'password' => $password])->assignRole(Role::ORGANIZER);

        $browser = StaffActor::submitPassword($email, $password)->see('Sécurisez votre compte');
        $browser->go('/admin/familles')->see('Sécurisez votre compte')->dontSee('Gestion des familles');

        return $browser;
    });

    $scenario->step("Il active l'application d'authentification et accède au site", ['EXI-ROL-10'], function () use ($browser, $email, $password) {
        $browser->click('@setup-code-link')
            ->fill('[name="password"]', $password)
            ->click('@confirm-password-button')
            ->clickButton('Activer')
            ->clickButton('Continuer');

        $secret = decrypt(User::where('email', $email)->sole()->two_factor_secret);
        foreach (str_split(app(Google2FA::class)->getCurrentOtp($secret)) as $index => $digit) {
            $browser->fill('[aria-label="Character '.($index + 1).' of 6"]', $digit);
        }

        $browser->clickButton('Confirmer')->see('Activée');

        $browser->go('/admin/familles')->see('Gestion des familles');
    });

    $scenario->step('À la connexion suivante, le mot de passe seul ne suffit pas', ['EXI-ROL-10'], function () use ($email, $password) {
        $browser = StaffActor::submitPassword($email, $password)->see("Code d'authentification");
        $browser->go('/admin/familles')->see('Se connecter à votre compte')->dontSee('Gestion des familles');

        StaffActor::login($email, $password)->open('/admin/familles', 'Gestion des familles');
    });

    $scenario->finish();
});
