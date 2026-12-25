<?php

use App\Models\Child;
use App\Models\EmailToken;
use App\Models\GeneratedPdf;
use App\Models\GiftRequest;
use App\Models\Season;
use App\Services\SeasonService;
use App\SystemTests\SystemTestCleaner;
use Illuminate\Support\Facades\Storage;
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
| Parcours nominal : une saison complète sans incident, de la création de la saison
| à la remise des cadeaux. Chaque étape cite les exigences couvertes (_doc/exigences.md).
*/

it('déroule une saison complète sans incident', function () {
    $scenario = Scenario::start(
        'NOM-01',
        "Parcours nominal d'une saison",
        "L'administrateur crée la saison, deux familles s'inscrivent (formulaire en étapes, justificatif), "
        .'les familles et les cadeaux sont validés, les cartes imprimées, les cadeaux reçus, les confirmations '
        .'envoyées avec les créneaux, puis les cadeaux remis. Le temps est simulé en déplaçant les dates de la saison.',
        'Parcours nominal'
    );

    $alpha = TestFamily::make('nominal-alpha', 'Alice', 'Sapintest-Alpha', [
        TestChild::girl('Léa', 7, 'Peluche'),
        TestChild::boy('Noé', 10, 'Vélo', height: 140),
    ]);
    $beta = TestFamily::make('nominal-beta', 'Bruno', 'Sapintest-Beta', [
        TestChild::boy('Hugo', 9, 'Baskets', shoeSize: '34'),
    ], anonymous: true, address: 1);

    $scenario->step('Paramètres de test appliqués (communes, justificatif, formulaire en étapes, format des codes), aucune saison de test', ['EXI-PAR-01'], function () {
        TestSettings::applyBaseline();
        app(SystemTestCleaner::class)->purgeTestSeasons();
    });

    $scenario->step("Sans saison, l'accueil invite à revenir plus tard et ne propose pas de lien", ['EXI-SAI-04', 'EXI-GEN-02'], function () {
        BrowserSession::open('/')
            ->see('À bientôt')
            ->see("Aucune période de demandes n'est actuellement programmée")
            ->dontSee("Recevoir le lien d'accès")
            ->dontSee('Se connecter');
    });

    $admin = $scenario->step("L'administrateur de test se connecte", ['EXI-ROL-01'], fn () => StaffActor::admin());

    $scenario->step("L'administrateur crée la saison avec une plage de retrait", ['EXI-SAI-01', 'EXI-SAI-02'], function () use ($admin) {
        $pickupStart = now()->addDays(20)->setTime(14, 0);

        $admin->open('/admin/saisons', 'Gestion des saisons')
            ->browser->clickButton('Nouvelle saison')
            ->fill(BrowserSession::model('name'), TestSeason::name('Parcours nominal'))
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
            ->fill(BrowserSession::model('pickupEntries.0.end_datetime'), $pickupStart->addHours(2)->format('Y-m-d\TH:i'))
            ->clickButton('Créer')
            ->see('Saison créée avec succès')
            ->see(TestSeason::name('Parcours nominal'));

        $season = Season::getActive();
        expect($season?->name)->toBe(TestSeason::name('Parcours nominal'))
            ->and($season->pickupSlots()->count())->toBe(1);
    });

    $scenario->step("L'accueil affiche la saison ouverte, son agenda et le formulaire de demande de lien", ['EXI-SAI-04', 'EXI-SAI-05'], function () {
        BrowserSession::open('/')
            ->see('Demande de cadeau')
            ->see("Recevoir le lien d'accès")
            ->see('Ouverture des inscriptions')
            ->see('Clôture des inscriptions')
            ->see(now()->addDays(10)->format('d/m/Y'))
            ->see('Créneaux de récupération des cadeaux');
    });

    $scenario->step('La famille Alpha demande un lien et reçoit l\'e-mail d\'accès', ['EXI-LIE-01', 'EXI-MAI-01', 'EXI-MAI-06', 'EXI-GEN-03'], function () use ($alpha) {
        (new FamilyActor($alpha))->requestAccessLink();

        $mail = Mailbox::latestFor($alpha->email)
            ->assertSubjectContains('Votre demande de cadeau')
            ->assertContains('4 jours');
        expect($mail->hasFormLink())->toBeTrue()
            ->and($mail->replyTo)->toBe([TestSettings::REPLY_TO])
            ->and($mail->text)->not->toBe('');
    });

    $scenario->step('La famille Alpha remplit le formulaire en étapes (2 enfants, justificatif) et envoie sa demande', ['EXI-ELI-01', 'EXI-ELI-02', 'EXI-FOR-01', 'EXI-FOR-02', 'EXI-FOR-03', 'EXI-FOR-04', 'EXI-FOR-05', 'EXI-FOR-06', 'EXI-FOR-07', 'EXI-FOR-09', 'EXI-FOR-10'], function () use ($alpha, $scenario) {
        (new FamilyActor($alpha))
            ->openLinkFromLatestMail()
            ->acceptConditions()
            ->fillFamilyInformation()
            ->uploadProof()
            ->chooseAnonymous(false)
            ->fillChildren()
            ->submit();

        $request = $alpha->request();
        expect($request->status)->toBe(GiftRequest::STATUS_PENDING)
            ->and($request->children)->toHaveCount(2)
            ->and($request->children->pluck('status')->unique()->all())->toBe([Child::STATUS_PENDING])
            ->and($request->proof_of_habitation_path)->not->toBeNull()
            ->and(Storage::disk('local')->exists($request->proof_of_habitation_path))->toBeTrue()
            ->and($alpha->model()->phone)->toStartWith('+41')
            ->and($request->children->firstWhere('first_name', 'Noé')->height)->toBe(140);
        $scenario->note('Téléphone enregistré au format E.164 : '.$alpha->model()->phone);
    });

    $scenario->step('La famille Beta (demande anonyme, baskets avec pointure) s\'inscrit', ['EXI-FOR-07', 'EXI-FOR-09', 'EXI-FOR-11'], function () use ($beta) {
        (new FamilyActor($beta))->register();

        $request = $beta->request();
        $hugo = $request->children->first();
        expect($request->status)->toBe(GiftRequest::STATUS_PENDING)
            ->and($hugo->shoe_size)->toBe('34')
            ->and($hugo->height)->toBeNull()
            ->and($hugo->anonymous)->toBeTrue();
    });

    $scenario->step('Une seconde visite de la famille Alpha ouvre sa demande existante en modification', ['EXI-FOR-01', 'EXI-FOR-11', 'EXI-LIE-03'], function () use ($alpha) {
        $family = (new FamilyActor($alpha))->requestAccessLink()->openLinkFromLatestMail();
        $family->browser->see('Modifier votre demande')->dontSee('Conditions');

        expect(EmailToken::where('email', $alpha->email)->count())->toBe(1);
    });

    $scenario->step('Temps simulé : la date limite d\'inscription est passée, l\'accueil ne propose plus de lien', ['EXI-SAI-06'], function () {
        TimeMachine::closeRegistrations(Season::getActive());

        BrowserSession::open('/')
            ->see('Inscriptions closes')
            ->dontSee("Recevoir le lien d'accès");
    });

    $scenario->step('Le validateur valide les deux familles (file par ordre d\'arrivée)', ['EXI-VAF-01', 'EXI-VAF-02'], function () use ($admin, $alpha, $beta) {
        $admin->open('/admin/validation-familles', '2 famille(s) en attente');
        $admin->validateFamily($alpha)->validateFamily($beta);
        $admin->browser->see('Toutes les familles ont été traitées');

        expect(StaffActor::requestStatus($alpha))->toBe(GiftRequest::STATUS_VALIDATED)
            ->and(StaffActor::requestStatus($beta))->toBe(GiftRequest::STATUS_VALIDATED);
    });

    $scenario->step('Le validateur valide les cadeaux des enfants', ['EXI-VAE-01', 'EXI-VAE-02'], function () use ($admin, $alpha, $beta) {
        $admin->open('/admin/validation', '3 enfant(s) en attente');
        $admin->validateAllChildren($alpha)->validateAllChildren($beta);
        $admin->browser->see('Tous les enfants des familles validées ont été traités');

        expect([...StaffActor::childStatuses($alpha), ...StaffActor::childStatuses($beta)])->toEqual([
            'Léa' => Child::STATUS_VALIDATED, 'Noé' => Child::STATUS_VALIDATED, 'Hugo' => Child::STATUS_VALIDATED,
        ]);
    });

    $scenario->step("L'organisateur imprime les cartes : numéros de famille et codes attribués", ['EXI-ETI-01', 'EXI-ETI-02', 'EXI-ETI-05'], function () use ($admin, $alpha, $beta, $scenario) {
        $admin->printLabels(3)->browser->see('Historique des PDF générés')->see('Télécharger');

        $alphaRequest = $alpha->request();
        $betaRequest = $beta->request();
        expect($alphaRequest->family_number)->toBe(1)
            ->and($betaRequest->family_number)->toBe(2)
            ->and($alphaRequest->children->pluck('code')->sort()->values()->all())->toBe(['T001/1', 'T001/2'])
            ->and($betaRequest->children->first()->code)->toBe('T002/1')
            ->and($alphaRequest->children->pluck('status')->unique()->all())->toBe([Child::STATUS_PRINTED]);

        $pdf = GeneratedPdf::where('season_id', Season::getActive()->id)->latest()->first();
        expect($pdf->children_count)->toBe(3)
            ->and(str_starts_with((string) Storage::disk('local')->get($pdf->path), '%PDF'))->toBeTrue();

        $scenario->note('Codes : '.$alphaRequest->children->pluck('code')->implode(', ').', '.$betaRequest->children->first()->code);
    });

    $scenario->step('Chaque famille reçoit une seule fois l\'e-mail « demande complète »', ['EXI-ETI-04', 'EXI-MAI-04'], function () use ($alpha, $beta) {
        Mailbox::latestFor($alpha->email, 'Votre demande est complète')->assertContains('Sapintest-Alpha', 'Léa', 'Noé');
        Mailbox::latestFor($beta->email, 'Votre demande est complète')->assertContains('Hugo');

        expect(Mailbox::for($alpha->email)->filter(fn ($mail) => str_contains($mail->subject, 'complète')))->toHaveCount(1);
    });

    $scenario->step("L'accueil réceptionne les cadeaux par numéro de famille", ['EXI-REC-01', 'EXI-REC-02'], function () use ($admin, $alpha, $beta) {
        $admin->open('/admin/reception', 'Entrez un numéro de famille')->browser->dontSee('Léa')->dontSee('Hugo');
        $admin->receiveGifts($alpha);
        $admin->browser->dontSee($alpha->lastName)->dontSee($alpha->email);
        $admin->receiveGifts($beta);

        expect([...StaffActor::childStatuses($alpha), ...StaffActor::childStatuses($beta)])->toEqual([
            'Léa' => Child::STATUS_RECEIVED, 'Noé' => Child::STATUS_RECEIVED, 'Hugo' => Child::STATUS_RECEIVED,
        ]);
    });

    $scenario->step("L'organisateur envoie les confirmations : créneaux attribués automatiquement", ['EXI-CON-01', 'EXI-CON-03', 'EXI-CON-04'], function () use ($admin, $alpha, $beta, $scenario) {
        $admin->open('/admin/confirmations', 'Liste des familles')
            ->browser->see($alpha->fullName())->see($beta->fullName())->see('14:00 - 14:30')
            ->dontSee('pas assez de créneaux')
            ->clickButton('Envoi des confirmations')
            ->clickButton("Prévisualiser l'e-mail")->see("Prévisualisation de l'e-mail")->click('✕');
        $admin->sendConfirmations(2);

        $alphaRequest = $alpha->request();
        expect($alphaRequest->slot_start_datetime?->format('H:i'))->toBe('14:00')
            ->and($beta->request()->slot_start_datetime?->format('H:i'))->toBe('14:00')
            ->and($alphaRequest->children->whereNull('confirmation_email_sent_at'))->toHaveCount(0);
        $scenario->note('Créneau des deux familles : '.$alphaRequest->slot_start_datetime->format('d.m.Y H:i').' (2 familles par créneau de 30 minutes)');
    });

    $scenario->step("L'e-mail « cadeaux prêts » contient le créneau, l'adresse et le responsable", ['EXI-MAI-05', 'EXI-CON-03'], function () use ($alpha) {
        $slot = $alpha->request()->slot_start_datetime;

        Mailbox::latestFor($alpha->email, 'Les cadeaux sont prêts')
            ->assertContains('Sapintest-Alpha', '14:00 - 14:30', 'Rue Pestalozzi 6', TestSeason::RESPONSIBLE_NAME, TestSeason::RESPONSIBLE_PHONE, TestSeason::RESPONSIBLE_EMAIL, $slot->format('Y'));
    });

    $scenario->step("L'accueil remet les cadeaux (tout d'un coup pour Alpha, un par un pour Beta)", ['EXI-REM-01'], function () use ($admin, $alpha, $beta) {
        $admin->deliverGifts($alpha, allAtOnce: true)->deliverGifts($beta, allAtOnce: false);

        expect([...StaffActor::childStatuses($alpha), ...StaffActor::childStatuses($beta)])->toEqual([
            'Léa' => Child::STATUS_GIVEN, 'Noé' => Child::STATUS_GIVEN, 'Hugo' => Child::STATUS_GIVEN,
        ]);
    });

    $scenario->step('Le suivi et le tableau de bord montrent les trois cadeaux donnés', ['EXI-SUI-01'], function () use ($admin) {
        $admin->open('/admin/suivi', 'Léa')->browser->see('Donné')->see('Hugo');
        $admin->open('/admin', 'Tableau de bord');
    });

    $scenario->step('Temps simulé : fin de saison, l\'accueil n\'a plus de saison active', ['EXI-SAI-03', 'EXI-SAI-04', 'EXI-GEN-04'], function () use ($alpha) {
        $season = Season::getActive();
        TimeMachine::endSeason($season);

        expect(app(SeasonService::class)->getCurrentStatus()['status'])->toBe('none')
            ->and($alpha->request($season->fresh()))->not->toBeNull();
        BrowserSession::open('/')->see('À bientôt');
    });

    $scenario->finish();
});
