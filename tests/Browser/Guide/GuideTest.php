<?php

use App\Models\Child;
use App\Models\GeneratedPdf;
use App\Models\GiftRequest;
use App\Models\Role;
use App\Models\Season;
use App\SystemTests\SystemTestCleaner;
use Illuminate\Support\Facades\Storage;
use Tests\Browser\Guide\Support\Guide;
use Tests\Browser\System\Support\BrowserSession;
use Tests\Browser\System\Support\FamilyActor;
use Tests\Browser\System\Support\Mailbox;
use Tests\Browser\System\Support\StaffActor;
use Tests\Browser\System\Support\TestChild;
use Tests\Browser\System\Support\TestFamily;
use Tests\Browser\System\Support\TestSeason;
use Tests\Browser\System\Support\TestSettings;
use Tests\Browser\System\Support\TimeMachine;

/*
| Illustrated guide (php artisan system-test:guide): a whole season played in the browser. Each call to
| $guide->step() / phone() / mail() / pdf() takes the picture of the page as it is at that moment, with the
| explanation shown next to it. The texts are for the charity team: simple French, no technical words.
*/

it('raconte une saison complète, étape par étape', function () {
    config(['mail.rate_limit_seconds' => 1]);
    TestSettings::applyBaseline();
    app(SystemTestCleaner::class)->purgeTestSeasons();

    $guide = new Guide;
    $seasonName = TestSeason::name('Noël '.now()->format('Y'));

    $alice = TestFamily::make('alice', 'Alice', 'Montsapin', [
        TestChild::girl('Léa', 7, 'Peluche'),
        TestChild::boy('Noé', 10, 'Vélo', height: 140),
    ]);
    $bruno = TestFamily::make('bruno', 'Bruno', 'Clairétoile', [
        TestChild::boy('Hugo', 9, 'Baskets', shoeSize: '34'),
    ], anonymous: true, address: 1);
    $carla = new TestFamily('carla@'.config('system_tests.email_domain'), 'Carla', 'Valdhiver', 'Rue du Lac', '12', '1400',
        'Yverdon-les-Bains', '079 555 12 34', [TestChild::girl('Mia', 5, 'Puzzle')]);

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Préparer le site', Guide::ACTOR_ADMIN,
        "Avant d'ouvrir les inscriptions, l'administrateur se connecte, vérifie les réglages et invite l'équipe. "
        ."La plupart des réglages sont conservés d'une année à l'autre : il suffit de les relire.");

    $guide->phone('Le site avant la saison',
        "Tant qu'aucune saison n'est ouverte, les familles voient seulement ce message. Aucune demande n'est possible.\n\n"
        ."L'équipe se connecte à une adresse séparée, `/login` : la page des familles ne montre aucun bouton de connexion.",
        BrowserSession::open('/')->see('À bientôt'));

    $login = BrowserSession::open('/login')
        ->fill('[name="email"]', config('system_tests.admin.email'))
        ->fill('[name="password"]', config('system_tests.admin.password'));
    $guide->step("Se connecter à l'administration",
        "Chaque membre de l'équipe a son propre compte. Les pages visibles dans le menu dépendent de son rôle.",
        $login, [
            '[name="email"]' => "L'adresse e-mail et le mot de passe du compte.",
            '[name="remember"], [data-flux-checkbox]' => '« Se souvenir de moi » : à cocher seulement sur un appareil personnel. Le code de sécurité n\'y est alors plus demandé pendant 90 jours.',
            '[data-test="login-button"]' => 'Ouvre la session.',
        ]);

    $admin = StaffActor::admin();
    $challenge = StaffActor::submitPassword(config('system_tests.admin.email'), config('system_tests.admin.password'))
        ->see("Code d'authentification");
    $guide->step('Confirmer avec un code de sécurité',
        "Les administrateurs et les organisateurs doivent prouver leur identité une seconde fois : avec un code d'une application "
        ."d'authentification, un code reçu par e-mail ou une clé d'accès (empreinte, visage).\n\n"
        ."À la première connexion, le site demande de choisir l'une de ces méthodes. Les autres rôles n'ont pas cette étape.",
        $challenge);

    $admin->open('/admin/parametres', 'Paramètres du site');
    $guide->step('Vérifier les paramètres',
        "Ces règles s'appliquent directement au formulaire des familles.",
        $admin->browser, [
            BrowserSession::model('allowedCities') => 'Seules les familles de ces communes peuvent faire une demande.',
            BrowserSession::model('maxConsecutiveYears', 'live') => "Limite d'années de suite. Avec 3, une famille servie les deux dernières années doit attendre un an. 0 désactive la limite.",
            BrowserSession::model('maxChildAge', 'live') => 'Âge maximum des enfants.',
            BrowserSession::model('proofOfHabitationEnabled') => 'Demande une photo ou un PDF prouvant le domicile.',
            BrowserSession::model('registrationBlocked') => 'Ferme immédiatement les inscriptions, même en pleine saison.',
        ]);

    $admin->open('/admin/parametres-cadeaux', 'Gestion des cadeaux');
    $guide->step('Régler les cadeaux',
        'Un mot par ligne. Les majuscules et les accents ne comptent pas : « velo » et « Vélo » sont identiques.',
        $admin->browser, [
            BrowserSession::model('giftSuggestions') => 'Les idées proposées à la famille. Elle peut aussi écrire autre chose.',
            BrowserSession::model('giftRestrictions') => 'Les cadeaux refusés par le formulaire.',
            BrowserSession::model('giftsWithShoeSize') => 'Pour ces cadeaux, la pointure est demandée.',
            BrowserSession::model('giftsWithSize') => "Pour ces cadeaux, la taille de l'enfant est demandée.",
        ]);

    $admin->open('/admin/parametres-textes', 'Texte');
    $guide->step('Adapter les textes',
        "Les textes des pages et des e-mails envoyés aux familles se modifient ici, rangés par onglet. Un texte laissé vide reprend le texte d'origine.",
        $admin->browser, ['.tab-bar' => 'Un onglet par sujet. Tous les onglets sont enregistrés ensemble.']);

    $admin->open('/admin/messages-validation', 'Messages prédéfinis');
    $guide->step('Préparer les messages de validation',
        'Les phrases souvent envoyées aux familles sont enregistrées une fois, puis insérées en un clic pendant la validation.',
        $admin->browser, ['text=Ajouter un message' => 'Ajoute une phrase à la liste.']);

    // The page lists the real accounts of the local database: only the invitation form is shown
    $admin->open('/admin/utilisateurs', 'Inviter un utilisateur')
        ->browser->fill('#invitation-email', 'accueil@'.config('system_tests.email_domain'))
        ->check('.checkbox-option input[value="'.Role::RECEPTION.'"]');
    $guide->step("Inviter les membres de l'équipe",
        "Dans la page « Utilisateurs », l'administrateur invite chaque personne. Elle reçoit un e-mail avec un lien valable 7 jours et choisit son mot de passe.\n\n"
        .'Le tableau des accès par rôle se trouve à la fin de ce guide.',
        $admin->browser, [
            '#invitation-email' => 'Adresse de la personne.',
            '.checkbox-group' => 'Son ou ses rôles, qui décident des pages visibles.',
            "text=Envoyer l'invitation" => "Envoie l'e-mail d'invitation.",
        ], only: 'form.card.page-stack');

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Créer la saison', Guide::ACTOR_ADMIN,
        "La saison fixe toutes les dates. Le site s'ouvre et se ferme tout seul selon ces dates : il n'y a pas de bouton « ouvrir ».");

    $admin->open('/admin/saisons', 'Gestion des saisons');
    $guide->step('Ouvrir la page « Saisons »',
        'Les saisons précédentes et leurs demandes sont conservées. Deux saisons ne peuvent pas se chevaucher.',
        $admin->browser, ['text=Nouvelle saison' => 'Ouvre le formulaire de création.'], hide: 'tbody tr');

    $admin->fillSeasonForm($seasonName);
    $guide->step('Remplir la saison',
        'Les dates, le lieu de retrait et la personne responsable apparaissent ensuite sur le site et dans les e-mails.',
        $admin->browser, [
            BrowserSession::model('startDate') => 'Le site accepte les demandes à partir de ce jour.',
            BrowserSession::model('endDate') => 'Fin de la saison, après la remise des cadeaux.',
            BrowserSession::model('modificationDeadline') => "Dernier jour pour s'inscrire ou modifier une demande.",
            BrowserSession::model('maxGifts') => 'Facultatif : une fois ce nombre atteint, les nouvelles familles ne peuvent plus s\'inscrire.',
            BrowserSession::model('familyLimitPerSlot') => 'Nombre de familles reçues en même temps…',
            BrowserSession::model('slotDurationMinutes') => '… et durée de chaque créneau.',
            BrowserSession::model('responsibleName') => 'Contact donné aux familles en cas de question.',
            BrowserSession::model('pickupEntries.0.start_datetime') => 'Jour et heures de remise. Le site découpe cette plage en créneaux : ici 2 heures, soit 4 créneaux de 30 minutes pour 2 familles chacun, donc 8 familles.',
            'text=Créer' => 'Enregistre la saison.',
        ], hide: '.table-container');

    $admin->saveNewSeason($seasonName);
    $guide->step('La saison est active',
        'La date du jour est comprise dans la saison : son statut est « Active » et toutes les pages de gestion travaillent sur elle.',
        $admin->browser, ["text={$seasonName}" => '« Modifier » permet de changer les dates ou d\'ajouter une plage de retrait plus tard.'],
        hide: 'tbody tr:not(:first-child)');

    $guide->phone("L'accueil est ouvert aux familles",
        "Le formulaire de demande est apparu tout seul, avec l'agenda de la saison.",
        BrowserSession::open('/')->see("Recevoir le lien d'accès"), [
            '#email' => 'La famille commence ici, avec son adresse e-mail.',
            'text=Créneaux de récupération des cadeaux' => 'Les dates viennent de la saison.',
        ]);

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('La famille fait sa demande', Guide::ACTOR_FAMILY,
        "La famille n'a ni compte ni mot de passe : elle reçoit un lien personnel par e-mail. Elle peut tout faire depuis son téléphone. "
        .'Nous suivons Alice Montsapin, qui a deux enfants.');

    $family = (new FamilyActor($alice))->fillAccessLinkForm();
    $guide->phone('Demander le lien', "La famille écrit son adresse e-mail et demande son lien d'accès.", $family->browser, [
        '#email' => 'Adresse à laquelle toute la correspondance sera envoyée.',
        "text=Recevoir le lien d'accès" => "Envoie l'e-mail.",
    ]);

    $family->sendAccessLinkForm();
    $guide->phone("L'e-mail est parti",
        "La page explique quoi faire si l'e-mail n'arrive pas. Redemander un lien renvoie le même lien, de nouveau valable 4 jours.", $family->browser);

    $guide->mail("L'e-mail avec le lien",
        'Le lien ouvre le formulaire de cette famille. Il reste valable 4 jours et peut être ouvert plusieurs fois.', Mailbox::latestFor($alice->email));

    $family->openLinkFromLatestMail()->browser->see('Conditions');
    $guide->phone('Condition 1 : les années précédentes',
        "Avant le formulaire, trois conditions s'affichent l'une après l'autre. La première rappelle la limite d'années de suite. "
        .'Le site la contrôle aussi lui-même : une famille à la limite voit « Pas de demande cette année ».',
        $family->browser, ["text=J'ai compris" => 'Passe à la condition suivante.']);

    $family->acceptConsecutiveYears();
    $guide->phone('Condition 2 : venir chercher le cadeau',
        "La famille s'engage à venir à la date et à l'adresse prévues dans la saison.", $family->browser, ['text=Je confirme' => 'Accepte la condition.']);

    $family->acceptPickup()->chooseCity();
    $guide->phone('Condition 3 : la commune',
        "Seules les communes autorisées dans les paramètres sont proposées. Une famille d'une autre commune ne peut pas continuer.",
        $family->browser, [BrowserSession::model('selectedCity') => 'Liste des communes autorisées.']);

    $family->confirmCity()->fillFamilyFields();
    $guide->phone('Les informations de la famille',
        "Tous les champs sont obligatoires. L'adresse est vérifiée auprès de la Poste et le téléphone doit être un numéro suisse.",
        $family->browser, [
            '#streetNameWizard' => 'Une adresse inconnue de la Poste est refusée.',
            '#phoneWizard' => 'Numéro où joindre la famille.',
            'text=Continuer' => "Contrôle les champs et passe à l'étape suivante.",
        ]);

    $family->browser->clickButton('Continuer');
    $family->attachProof();
    // The file is stored without the file window (see BrowserSession::attach): its name is put in the field, as after a real choice
    $family->browser->script(<<<'JS'
        () => {
            const files = new DataTransfer();
            files.items.add(new File([''], 'facture.png'));
            document.querySelector('#proofOfHabitationWizard').files = files.files;
        }
    JS);
    $guide->phone('Le justificatif de domicile',
        "La famille joint une photo ou un PDF, par exemple une facture. Le document sert uniquement à vérifier l'adresse : "
        .'il est supprimé automatiquement une semaine après la fin de la saison.',
        $family->browser, ['#proofOfHabitationWizard' => 'Choisir un fichier ou prendre une photo.']);

    $family->browser->clickButton('Continuer')->see('Demande anonyme');
    $guide->phone('Afficher ou masquer les prénoms',
        "Les cartes sont lues par les personnes qui offrent les cadeaux. La famille choisit si le prénom de l'enfant y figure.",
        $family->browser, [
            'text=Non, afficher les prénoms' => 'Le prénom est écrit sur la carte.',
            'text=Oui, masquer les prénoms' => "Le prénom n'est pas écrit sur la carte.",
        ]);

    // Click outside the gift field: closes its list of suggestions
    $closeSuggestions = fn () => $family->browser->script('() => document.body.click()');
    $family->chooseAnonymous(false)->fillChild(0, $alice->children[0]);
    $closeSuggestions();
    $guide->phone('Le premier enfant', 'Une page par enfant : prénom, genre, année de naissance et cadeau souhaité.',
        $family->browser, [
            BrowserSession::model('children.0.birth_year') => "L'âge maximum est contrôlé aussitôt.",
            BrowserSession::model('children.0.gift', 'live') => 'Une idée de la liste ou un texte libre.',
            'text=Ajouter un autre enfant' => 'Ouvre une page pour le suivant.',
        ]);

    $family->browser->clickButton('Ajouter un autre enfant')->see('Enfant 2');
    $family->fillChild(1, $alice->children[1]);
    $closeSuggestions();
    $guide->phone('Un cadeau qui demande la taille',
        'Noé souhaite un vélo : le champ « Taille » est apparu, car « vélo » figure dans les cadeaux avec taille. Des chaussures feraient apparaître la pointure.',
        $family->browser, [
            BrowserSession::model('children.1.height') => 'Demandée seulement pour certains cadeaux.',
            'text=Valider et voir le résumé' => 'Termine la saisie des enfants.',
        ]);

    $family->browser->clickButton('Valider et voir le résumé')->see('Résumé');
    $guide->phone('Relire et envoyer', "Rien n'est enregistré avant ce bouton. La famille peut revenir en arrière pour corriger.",
        $family->browser, ['text=Envoyer ma demande' => 'Envoie la demande.']);

    $family->submit();
    $guide->phone('La demande est enregistrée',
        "La famille et chacun de ses enfants sont maintenant « À valider ».\n\n"
        ."Jusqu'à la date limite, la famille peut redemander son lien et modifier sa demande. Si elle change ses données, la demande repasse en validation.",
        $family->browser);

    (new FamilyActor($bruno))->register();
    $carla->createInDatabase(Season::getActive(), GiftRequest::STATUS_PENDING, Child::STATUS_PENDING);

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Valider les familles', Guide::ACTOR_VALIDATOR,
        "La validation se fait en deux temps, sur deux pages : d'abord **la famille** (adresse, justificatif), ensuite **les cadeaux**. "
        .'Deux autres familles se sont inscrites entre-temps : Bruno Clairétoile et Carla Valdhiver.');

    $validator = StaffActor::withRoles('validateur', [Role::VALIDATOR], 'Équipe Validation');
    $validator->open('/admin/validation-familles', '3 famille(s) en attente')
        ->browser->see($alice->lastName)->dontSee('Doublon potentiel');
    $guide->step('Contrôler la première famille',
        "Les familles arrivent une par une, la plus ancienne d'abord. Deux validateurs peuvent travailler en même temps : ils ne reçoivent jamais la même famille.\n\n"
        .'Si la famille ressemble à une autre déjà connue, un avertissement « Doublon potentiel » apparaît en haut.',
        $validator->browser, [
            'text=3 famille(s) en attente' => 'Nombre de familles à traiter.',
            'text=Valider la famille' => 'Tout est en ordre.',
            'text=Demander correction' => 'Il manque quelque chose : la famille pourra corriger.',
            'text=Refuser définitivement' => 'La famille ne peut pas être acceptée.',
            'text=Passer au suivant' => 'Laisse cette famille en attente et montre la suivante.',
        ]);

    $validator->validateFamily($alice)->fillFamilyRejection($bruno, 'Le numéro de téléphone ne répond pas, merci de le vérifier.');
    $guide->step('Demander une correction',
        'Alice est validée. Pour Bruno, le téléphone ne répond pas : le validateur demande une correction. La famille passe au statut « Refusé », '
        .'ce qui signifie « correction attendue ».',
        $validator->browser, [
            BrowserSession::model('rejectionComment') => 'Ce texte est envoyé tel quel à la famille. 10 caractères au minimum.',
            'text=Insérer' => "Ajoute l'un des messages préparés.",
            'text=Confirmer' => "Envoie l'e-mail.",
        ]);
    $validator->confirmFamilyRejection($bruno);

    $guide->mail("L'e-mail de correction", 'La famille reçoit le motif et son lien personnel, valable 4 jours.', Mailbox::latestFor($bruno->email, 'nécessite une correction'));

    $validator->fillFamilyRejection($carla, 'Votre domicile est en dehors de notre zone de distribution.', final: true);
    $guide->step('Refuser définitivement',
        "À réserver aux cas sans solution : la famille est exclue, tous ses enfants sont refusés et elle ne peut plus faire de demande, même l'année suivante. "
        ."L'exclusion peut être levée dans la page « Familles ».",
        $validator->browser, [
            BrowserSession::model('rejectionComment') => 'Motif envoyé à la famille.',
            'text=Confirmer' => 'Refuse la famille et envoie l\'e-mail.',
        ]);
    $validator->confirmFamilyRejection($carla);

    $guide->mail("L'e-mail de refus", 'Il donne le motif, sans lien vers le formulaire.', Mailbox::latestFor($carla->email, 'Information concernant'));

    $brunoActor = (new FamilyActor($bruno))->openLinkFromLatestMail();
    $brunoActor->browser->see('Modifier votre demande')->fill('#phoneWizard', '078 765 43 21');
    $guide->phone('La famille corrige',
        'Le lien ouvre la demande déjà remplie. Bruno change son téléphone, parcourt les étapes et enregistre.',
        $brunoActor->browser, ['#phoneWizard' => 'Le nouveau numéro.']);
    $brunoActor->openLinkFromLatestMail()->modifyRequest(['#phoneWizard' => '078 765 43 21']);

    $validator->open('/admin/validation-familles', '1 famille(s) en attente')->browser->see($bruno->lastName)->dontSee('Doublon potentiel');
    $guide->step('La famille corrigée revient dans la file', 'La demande corrigée est de nouveau « À valider ». Le validateur la contrôle et la valide.',
        $validator->browser, ['text=Valider la famille' => 'Valide la famille corrigée.']);
    $validator->validateFamily($bruno);
    $validator->browser->see('Toutes les familles ont été traitées');

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Valider les cadeaux', Guide::ACTOR_VALIDATOR,
        'La seconde page ne montre que les familles déjà validées. Chaque enfant reçoit sa propre décision.');

    $giftComment = 'Merci de préciser la couleur du vélo et la taille des roues.';
    $validator->chooseChildDecisions($alice, ['Léa' => 'validated', 'Noé' => 'correction'], ['Noé' => $giftComment]);
    $noe = $alice->request()->children->firstWhere('first_name', 'Noé');
    $lea = $alice->request()->children->firstWhere('first_name', 'Léa');
    $guide->step('Décider pour chaque enfant',
        "La peluche de Léa est acceptée. Pour le vélo de Noé, il manque une précision.\n\nUn enfant peut rester « En attente » : la famille reviendra plus tard dans la file.",
        $validator->browser, [
            'input[value="validated"]'.BrowserSession::model("childDecisions.{$lea->id}", 'live') => 'Valider, demander une correction ou refuser : un choix par enfant.',
            BrowserSession::model("childComments.{$noe->id}") => 'Le commentaire est obligatoire pour une correction ou un refus.',
            'text=Soumettre la validation' => 'Enregistre toutes les décisions de la famille.',
        ]);
    $validator->submitChildDecisions($alice)->validateAllChildren($bruno);

    $guide->mail('Un seul e-mail par famille',
        'Les commentaires de tous les enfants sont réunis dans un seul message. La famille elle-même reste validée.', Mailbox::latestFor($alice->email, 'nécessite une correction'));

    $admin->open('/admin/relances?tab=children', 'Noé');
    $admin->browser->check('tbody .checkbox-input');
    $guide->step('Relancer si la famille ne répond pas',
        "La page « Relances », réservée à l'administrateur, montre qui n'a pas encore corrigé. D'autres onglets listent les personnes qui ont demandé un lien sans s'inscrire, "
        ."et les familles de l'an dernier à inviter à la nouvelle saison.",
        $admin->browser, [
            'tbody .checkbox-input' => 'Cocher les lignes à relancer.',
            'text=Envoyer le rappel' => 'Renvoie le même message, avec le lien valable 4 jours.',
        ]);

    (new FamilyActor($alice))->openLinkFromLatestMail()->modifyRequest(childChanges: [1 => ['gift' => 'Vélo rouge, roues 24 pouces']]);
    $validator->chooseChildDecisions($alice, ['Noé' => 'validated']);
    $guide->step('Valider le cadeau corrigé',
        "Seul Noé revient dans la file : Léa n'a pas changé et reste validée. Avec cette décision, tous les cadeaux de la saison sont validés.",
        $validator->browser, ['text=Vélo rouge' => 'La précision donnée par la famille.', 'text=Soumettre la validation' => 'Enregistre la décision.']);
    $validator->submitChildDecisions($alice);

    Season::getActive()->update(['start_date' => now()->subDays(15)->toDateString()]);
    TimeMachine::closeRegistrations(Season::getActive());
    $guide->phone('Les inscriptions se ferment',
        "Après la date limite, l'accueil ne propose plus de lien. Une famille inscrite peut encore consulter sa demande avec un lien valable, mais plus la modifier.",
        BrowserSession::open('/')->see('Inscriptions closes'));

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Imprimer les cartes', Guide::ACTOR_ORGANIZER,
        "Chaque cadeau validé reçoit une carte, à accrocher au sapin. C'est à l'impression que les numéros sont attribués.");

    $organizer = StaffActor::withRoles('organisateur', [Role::ORGANIZER], 'Équipe Organisation');
    $organizer->open('/admin/cartes', 'Génération des cartes')->browser->see('3 enfant(s) validé(s)');
    $guide->step('Générer le PDF',
        "On peut imprimer en plusieurs fois : seuls les enfants validés qui n'ont pas encore de carte sont pris.",
        $organizer->browser, [
            'text=3 enfant(s) validé(s)' => 'Nombre de cartes qui seront créées.',
            'text=Générer le PDF des cartes' => 'Crée le PDF et prévient les familles dont toutes les cartes sont prêtes.',
            'text=Réinitialiser les cartes imprimées' => 'En cas de problème : remet les enfants à « Validé ». Ils gardent leur numéro.',
        ]);

    $organizer->printLabels(3);
    $guide->step('Le PDF est prêt',
        'Les enfants passent à « Imprimé ». À partir de là, la famille ne peut plus modifier ces cadeaux.',
        $organizer->browser, ['text=Télécharger' => 'Chaque PDF reste disponible pour une réimpression.']);

    $codes = $alice->request()->children->sortBy('code')->pluck('code')->implode(' et ');
    $pdf = GeneratedPdf::where('season_id', Season::getActive()->id)->latest()->firstOrFail();
    $guide->pdf('Les cartes',
        "Le code identifie le cadeau jusqu'à la remise : une lettre, le numéro de la famille, puis le numéro de l'enfant. Les enfants d'Alice ont les codes **{$codes}**.\n\n"
        ."Hugo, dont la famille a demandé l'anonymat, n'a pas son prénom sur la carte.",
        (string) Storage::disk('local')->get($pdf->path));

    $guide->mail("L'e-mail « demande complète »", 'Chaque famille le reçoit une seule fois, quand toutes ses cartes sont imprimées.', Mailbox::latestFor($alice->email, 'complète'));

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Réceptionner les cadeaux', Guide::ACTOR_RECEPTION,
        "Les donateurs apportent les cadeaux avec leur carte. L'accueil les enregistre au fur et à mesure.");

    $reception = StaffActor::withRoles('accueil', [Role::RECEPTION], 'Équipe Accueil');
    $reception->openReception($alice)->selectReceivedGift($lea->fresh());
    $guide->step('Enregistrer un cadeau',
        "L'accueil tape le numéro de famille écrit sur la carte. Le nom et l'adresse de la famille ne sont jamais affichés ici.",
        $reception->browser, [
            BrowserSession::model('familyNumber', 'live.debounce.300ms') => 'Le numéro au milieu du code. Sur un téléphone, un clavier numérique s\'affiche.',
            "text={$lea->fresh()->code}" => "Choisir l'enfant dont le cadeau est arrivé.",
            'text=Marquer comme reçu' => 'Le cadeau passe à « Reçu ».',
        ]);
    $reception->receiveGifts($alice);
    $guide->step('Tout est arrivé pour cette famille', "Les cadeaux reçus disparaissent de la liste. Quand elle est vide, il n'en manque plus pour cette famille.", $reception->browser);
    $reception->receiveGifts($bruno);

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Convoquer les familles', Guide::ACTOR_ORGANIZER,
        'Chaque famille reçoit un créneau pour venir chercher ses cadeaux.');

    $organizer->openConfirmationActions()->browser->see('14:00 - 14:30');
    $guide->step('Les créneaux sont déjà attribués',
        "À l'ouverture de la page, chaque famille dont une carte est imprimée reçoit un créneau, au hasard, en commençant par les plus tôt. Un avertissement apparaît si les plages de la saison ne suffisent pas.",
        $organizer->browser, [
            'text=Envoyer les e-mails' => 'Envoie la convocation à toutes les familles de la liste.',
            "text=Prévisualiser l'e-mail" => "Montre le message avant l'envoi.",
            'text=Recalculer' => 'Redistribue tous les créneaux. Possible seulement avant le premier envoi.',
            'text=14:00 - 14:30' => 'Créneau de la famille : ici, deux familles par créneau.',
        ]);

    $organizer->sendConfirmations(2);
    $guide->step('Les convocations sont envoyées',
        "La date d'envoi s'affiche pour chaque famille. Les créneaux ne changent plus.\n\n"
        .'**Attention :** un nouvel envoi écrit à toutes les familles, pas seulement aux nouvelles.',
        $organizer->browser, ['text=e-mail(s) envoyé(s) avec succès' => "Confirmation de l'envoi."]);

    $guide->mail("L'e-mail de convocation", "Il contient le jour et l'heure, l'adresse de retrait et la personne à contacter.", Mailbox::latestFor($alice->email, 'cadeaux sont prêts'));

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Remettre les cadeaux', Guide::ACTOR_RECEPTION, 'Le jour du retrait, les familles se présentent à leur créneau.');

    $reception->openDelivery($alice);
    $guide->step('Trouver la famille et remettre ses cadeaux',
        "L'accueil cherche la famille par son nom, retrouve les paquets grâce aux codes, puis confirme la remise. Seuls les cadeaux « Reçu » sont affichés.",
        $reception->browser, [
            BrowserSession::model('searchName', 'live.debounce.300ms') => 'Quelques lettres du nom suffisent.',
            'text=Télécharger listing' => 'Liste à imprimer pour préparer les paquets avant la distribution.',
            'text=Remis' => 'Remet un seul cadeau.',
            'text=Tout remettre' => 'Remet tous les cadeaux de la famille.',
        ]);
    $reception->deliverGifts($alice);

    $organizer->open('/admin/convocations', 'Liste des familles')->browser->see('Retiré');
    $guide->step('Suivre les retraits en direct',
        "Pendant la distribution, l'organisateur garde la page « Convocations » ouverte : elle s'actualise toute seule et montre qui n'est pas encore venu.",
        $organizer->browser, [
            'text=À retirer' => 'Cette famille est attendue. Un clic sur son nom donne son téléphone.',
            'text=Afficher les familles ayant retiré' => 'Décocher pour ne garder que les familles attendues.',
        ]);
    $reception->deliverGifts($bruno);

    // ---------------------------------------------------------------------------------------------
    $guide->chapter('Suivre et terminer la saison', Guide::ACTOR_ADMIN,
        "Ces pages servent tout au long de la saison. À la fin, il n'y a rien à fermer à la main.");

    $admin->open('/admin', 'Tableau de bord');
    $guide->step('Le tableau de bord', 'Il résume la saison : familles et enfants à valider, corrections attendues et avancement des cadeaux. Ici, les trois cadeaux sont donnés.', $admin->browser);

    $admin->open('/admin/suivi', 'Hugo');
    $guide->step('Le suivi des enfants',
        "Tous les enfants de la saison avec leur statut. L'administrateur peut corriger un cadeau ou revenir d'une étape en cas d'erreur, par exemple de « Donné » à « Reçu ».",
        $admin->browser, [
            BrowserSession::model('statusFilter', 'live') => 'Pour voir, par exemple, les cadeaux pas encore arrivés.',
            BrowserSession::model('search', 'live.debounce.300ms') => 'Recherche par code, prénom, nom ou cadeau.',
            'text=Exporter PDF' => 'Liste à imprimer.',
        ]);

    TimeMachine::endSeason(Season::getActive());
    $guide->phone('La saison est terminée',
        "Le lendemain de la date de fin, l'accueil revient à son message d'attente. Les demandes sont conservées et les justificatifs de domicile supprimés une semaine plus tard.\n\n"
        ."L'année suivante, il suffit de créer une nouvelle saison, puis d'inviter les anciennes familles depuis la page « Relances ».",
        BrowserSession::open('/')->see('À bientôt'));

    $guide->finish();
});
