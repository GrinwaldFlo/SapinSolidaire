# Exigences de l'application Sapin Solidaire

Ce document rassemble les exigences fonctionnelles de l'application, établies à partir de :

- la documentation du dossier `_doc` (`implementation.md`, `emails.md`, `implentationPlanifiaction.md`, `database.md`, `security-review.md`) ;
- le guide `CLAUDE.md` ;
- le code source (composants Livewire, modèles, services) ;
- les décisions prises lors de la revue de ces exigences (voir « Décisions » en fin de document).

Chaque exigence a un identifiant `EXI-<DOMAINE>-<NN>`. Les tests système (`tests/Browser/System`) citent ces identifiants à chaque étape ; le rapport HTML (`php artisan system-test:run`) en déduit la couverture. **Le format des lignes de tableau est lu par le rapport : garder une exigence par ligne, l'identifiant dans la première colonne.**

Acteurs : famille, validateur de familles (`validateFamily`), validateur (`validator`), organisateur (`organizer`), accueil (`reception`), administrateur (`admin`), visiteur (`visitor`, aucun droit).

## Général

| Exigence | Description |
|---|---|
| EXI-GEN-01 | Les pages destinées aux familles et les e-mails sont en français, dans un langage simple. |
| EXI-GEN-02 | La page d'accueil des familles (`/`) ne montre aucun bouton de connexion ni d'inscription du personnel. |
| EXI-GEN-03 | Les e-mails sont envoyés de façon asynchrone par une file d'attente en base de données. |
| EXI-GEN-04 | Les données de toutes les saisons (familles, demandes, enfants) sont conservées après la fin de la saison. |
| EXI-GEN-05 | Le site de test (APP_ENV=test) est reconnaissable (fond rose) et le site local affiche un bandeau « Site en mode local ». |

## Saisons

| Exigence | Description |
|---|---|
| EXI-SAI-01 | L'administrateur crée et modifie une saison : nom, dates de début et de fin, date limite de modification, nombre maximum de cadeaux, adresse de retrait, limite de familles par créneau, durée d'un créneau, responsable (nom, téléphone, e-mail) et plages horaires de retrait. |
| EXI-SAI-02 | Les dates de deux saisons ne peuvent pas se chevaucher. |
| EXI-SAI-03 | Une seule saison est active à la fois (date du jour entre début et fin) ; les pages de gestion travaillent sur la saison active. |
| EXI-SAI-04 | Page d'accueil : saison active → formulaire de demande de lien ; saison future → date d'ouverture ; aucune saison → invitation à revenir plus tard. |
| EXI-SAI-05 | La page d'accueil affiche l'agenda de la saison : ouverture, clôture des inscriptions et plages de retrait des cadeaux. |
| EXI-SAI-06 | Après la date limite de modification, aucun lien ne peut être demandé et une famille inscrite consulte sa demande sans pouvoir la modifier. |
| EXI-SAI-07 | L'administrateur peut bloquer les inscriptions avec un motif : les familles voient le motif et le formulaire passe en lecture seule. |
| EXI-SAI-09 | Entre deux saisons, le site peut être verrouillé (`SITE_LOCKED=true` dans `.env`) : seule la page d'accueil reste disponible, avec son message habituel ; l'administration, la connexion et les formulaires des familles sont inaccessibles. Le verrou l'emporte même si une saison est active. |
| EXI-SAI-10 | Un lien d'accès ne peut être demandé que pendant une saison active, même par une requête envoyée sans passer par le formulaire. |
| EXI-SAI-11 | Les justificatifs de domicile sont supprimés automatiquement à partir du 7e jour après la fin de leur saison, même si le site est verrouillé ; les demandes et les PDF générés sont conservés. |
| EXI-SAI-12 | Un justificatif de domicile ne peut être ouvert que pendant sa saison (saison active), quel que soit le rôle. |
| EXI-SAI-08 | Quand le nombre maximum de cadeaux de la saison est atteint, une nouvelle famille ne peut plus s'inscrire ; une famille inscrite peut modifier sa demande sans ajouter d'enfant. Les enfants refusés ne comptent pas. |

## Lien d'accès

| Exigence | Description |
|---|---|
| EXI-LIE-01 | La famille saisit son adresse e-mail sur l'accueil et reçoit un lien personnel `/cadeau/{jeton}` vers le formulaire. |
| EXI-LIE-02 | Le lien est valable 4 jours à partir de la dernière demande ; un lien expiré ou inconnu affiche « Lien invalide ou expiré ». |
| EXI-LIE-03 | Une nouvelle demande pendant la validité du lien renvoie le même lien, valable 4 jours à partir de cette demande ; après expiration, un nouveau lien est créé (un seul lien valable par adresse). |
| EXI-LIE-04 | Les demandes de lien sont limitées : une par adresse pendant quelques secondes, un nombre maximum par adresse IP, et un blocage général avec alerte aux administrateurs en cas d'afflux. |

## Conditions d'éligibilité

| Exigence | Description |
|---|---|
| EXI-ELI-01 | Avant le formulaire, les conditions s'affichent une à une et doivent être acceptées : années consécutives, engagement à venir chercher le cadeau (date et adresse), commune de domicile. |
| EXI-ELI-02 | La commune doit faire partie de la liste des communes autorisées. |
| EXI-ELI-03 | Une famille ayant fait une demande (non refusée) les N−1 années précédentes ne peut pas faire de demande cette année (N configurable, 0 désactive la limite). |
| EXI-ELI-04 | Une famille exclue (refus définitif) ne peut plus faire de demande : la page affiche « Demande impossible » et le motif. |

## Formulaire de demande

| Exigence | Description |
|---|---|
| EXI-FOR-01 | L'adresse e-mail est affichée mais non modifiable ; les données d'une famille connue sont préremplies et une demande existante s'ouvre en modification. |
| EXI-FOR-02 | Prénom, nom, rue, numéro, code postal, ville et téléphone de la famille sont obligatoires. |
| EXI-FOR-03 | Le téléphone doit être un numéro suisse valide ; il est enregistré au format E.164. |
| EXI-FOR-04 | L'adresse est vérifiée avec l'API de la Poste suisse ; une adresse inconnue est refusée avec un message. Si la Poste ne répond pas, l'adresse est acceptée sans message pour la famille et les administrateurs sont alertés par e-mail (au maximum une fois par 24 heures). |
| EXI-FOR-05 | Si le paramètre est activé, un justificatif de domicile (image ou PDF, 10 Mo au plus) est obligatoire. |
| EXI-FOR-06 | Pour chaque enfant : prénom, genre, année de naissance et cadeau (suggestion ou texte libre) sont obligatoires ; l'enfant ne dépasse pas l'âge maximum ; deux enfants identiques (prénom, année, genre) sont refusés. |
| EXI-FOR-07 | La taille et la pointure ne sont demandées que pour certains cadeaux (mots-clés configurables) : pointure pour les chaussures, taille pour les cadeaux qui en ont besoin ; elles sont alors obligatoires. |
| EXI-FOR-08 | Les cadeaux interdits (mots-clés configurables, sans tenir compte des accents) sont refusés. |
| EXI-FOR-09 | La famille peut demander l'anonymat : les prénoms des enfants ne figurent pas sur les cartes. |
| EXI-FOR-10 | Si le paramètre est activé, le formulaire se remplit en étapes (famille, justificatif, anonymat, un enfant par étape) avec un résumé avant l'envoi. |
| EXI-FOR-11 | Une famille a une seule demande par saison ; à l'envoi, un message confirme l'enregistrement ou la modification. |
| EXI-FOR-12 | Lors d'une modification, une demande validée ne repasse « En attente » que si les données de la famille ou le justificatif changent ; un enfant validé inchangé garde sa validation, un enfant modifié repasse « En attente ». |
| EXI-FOR-13 | Un enfant refusé définitivement ou dont la carte est imprimée (Imprimé, Reçu, Donné) ne peut plus être modifié par la famille. |

## Validation des familles

| Exigence | Description |
|---|---|
| EXI-VAF-01 | La validation des familles est un processus séparé, sur sa propre page : les familles en attente sont présentées une à une, par ordre de dernière modification, avec le nombre de familles en attente. |
| EXI-VAF-02 | Le validateur peut valider la famille ; la famille suivante s'affiche. |
| EXI-VAF-03 | Le validateur peut demander une correction avec un commentaire (10 caractères au moins) : la demande passe « Refusé » et la famille reçoit un e-mail avec le motif et son lien d'accès (voir EXI-LIE-03). |
| EXI-VAF-04 | Le validateur peut refuser définitivement avec un commentaire : la famille reçoit un e-mail, elle est exclue et tous ses enfants sont refusés définitivement, y compris ceux dont la carte est imprimée (numéros et codes libérés, réutilisés à la prochaine impression). |
| EXI-VAF-05 | Les doublons potentiels (familles ressemblantes) sont signalés pendant la validation. |
| EXI-VAF-06 | Deux validateurs ne traitent pas la même famille en même temps (verrou). |

## Validation des cadeaux

| Exigence | Description |
|---|---|
| EXI-VAE-01 | La validation des enfants (cadeaux) est un processus séparé, sur une autre page : elle ne présente que les familles déjà validées ayant des enfants en attente. |
| EXI-VAE-02 | Pour chaque enfant en attente : valider, demander une correction ou refuser ; un commentaire est obligatoire pour une correction ou un refus ; au moins une décision est nécessaire. |
| EXI-VAE-03 | Les commentaires de correction et de refus des enfants sont réunis dans un seul e-mail de correction, avec le lien d'accès (voir EXI-LIE-03) ; la famille reste validée. |
| EXI-VAE-04 | Si la famille modifie sa demande pendant la validation, les décisions ne sont pas enregistrées. |

## Cartes cadeaux

| Exigence | Description |
|---|---|
| EXI-ETI-01 | L'organisateur génère le PDF des cartes des enfants validés de familles validées ; ces enfants passent « Imprimé ». |
| EXI-ETI-02 | À l'impression, la famille reçoit son numéro (prochain numéro disponible de la saison, un compteur et non un code aléatoire) et chaque enfant son numéro (prochain disponible dans la famille) et son code : préfixe + numéro de famille complété de zéros + « / » + numéro de l'enfant. |
| EXI-ETI-03 | Un numéro attribué ne change plus : une réimpression garde le code. |
| EXI-ETI-04 | À l'impression des cartes, un seul e-mail « demande complète » est envoyé par famille (et non par enfant), une fois toutes ses cartes imprimées, et jamais deux fois. |
| EXI-ETI-05 | Les PDF générés sont conservés dans un historique avec leur téléchargement. |
| EXI-ETI-06 | Les cartes imprimées peuvent être réinitialisées (retour à « Validé »). |

## Réception des cadeaux

| Exigence | Description |
|---|---|
| EXI-REC-01 | L'accueil doit saisir le numéro de famille exact pour voir les enfants « Imprimé » de cette famille (recherche exacte, aucune liste complète n'est affichée) et marque chaque cadeau « Reçu ». |
| EXI-REC-02 | La page de réception n'affiche pas les données personnelles de la famille (nom, adresse, contact). |

## Confirmations et créneaux

| Exigence | Description |
|---|---|
| EXI-CON-01 | À l'ouverture de la page, chaque famille ayant des cadeaux à retirer (« Imprimé » ou « Reçu » : un cadeau imprimé pas encore réceptionné est considéré comme reçu) et sans créneau en reçoit un, selon les plages, la durée et la limite de familles par créneau ; les familles sont prises dans un ordre aléatoire et les créneaux remplis du plus tôt au plus tard. |
| EXI-CON-02 | Un avertissement s'affiche si les créneaux ne suffisent pas pour toutes les familles. |
| EXI-CON-03 | Un e-mail par famille (et non par enfant) est envoyé aux familles ayant des cadeaux « Imprimé » ou « Reçu » ; la date d'envoi est enregistrée. |
| EXI-CON-04 | L'e-mail peut être prévisualisé avant l'envoi ; la liste montre les familles (avec leur numéro de famille), leurs enfants, leur créneau et la date du dernier e-mail ; elle est triée par créneau (familles sans créneau en dernier), puis par numéro de famille. |
| EXI-CON-05 | Les créneaux peuvent être recalculés pour toutes les familles (avec confirmation), tant qu'aucun e-mail de confirmation n'a été envoyé pour la saison ; ensuite le bouton est masqué et le recalcul refusé (les familles ne voient pas leur créneau changer). |

## Remise des cadeaux

| Exigence | Description |
|---|---|
| EXI-REM-01 | L'accueil recherche une famille par son nom de famille, voit ses cadeaux « Reçu » et les remet un par un ou tous ensemble (avec confirmation) : ils passent « Donné ». |

## Suivi

| Exigence | Description |
|---|---|
| EXI-SUI-01 | La page de suivi liste les enfants de la saison avec leur statut, avec recherche et filtre par statut. |
| EXI-SUI-02 | L'administrateur peut revenir d'une étape de distribution (Reçu → Imprimé, Donné → Reçu) ; l'action est journalisée. |

## Relances

| Exigence | Description |
|---|---|
| EXI-RLC-01 | L'administrateur peut renvoyer une demande de correction aux familles et enfants « Refusé » (même commentaire, lien d'accès valable 4 jours à partir de l'envoi). |
| EXI-RLC-02 | L'administrateur peut relancer les adresses qui ont demandé un lien sans s'inscrire ; un lien déjà ouvert ou relancé récemment ne peut pas être relancé. |
| EXI-RLC-03 | Une fois la nouvelle saison ouverte, l'administrateur peut inviter les familles de la saison précédente à demander un cadeau (lien d'accès valable 4 jours, texte personnalisable). Une famille déjà inscrite, exclue, à la limite d'années consécutives ou sans enfant ayant encore l'âge requis est listée avec le motif et ne peut pas être invitée. |

## Doublons de familles

| Exigence | Description |
|---|---|
| EXI-DOU-01 | L'administrateur lance à la demande l'analyse des doublons : les paires de familles dont la similarité atteint le seuil (55 % par défaut, réglable) sont listées par similarité décroissante. |
| EXI-DOU-02 | Une paire peut être ignorée, depuis la liste ou depuis la fenêtre de fusion : elle n'est plus proposée lors des analyses suivantes. |
| EXI-DOU-03 | Les paires ignorées sont listées et peuvent être restaurées : la paire est de nouveau proposée. |
| EXI-DOU-04 | Deux familles peuvent être fusionnées en choisissant la famille conservée : les demandes de l'autre famille lui sont rattachées et l'autre famille est supprimée ; la fusion est journalisée. |

## Rôles et accès

| Exigence | Description |
|---|---|
| EXI-ROL-01 | Le personnel se connecte sur `/login` ; un utilisateur peut avoir plusieurs rôles, dont les droits s'additionnent. |
| EXI-ROL-02 | Chaque page de gestion n'est accessible qu'aux rôles prévus (matrice de UserManagement) ; un utilisateur sans rôle n'a accès à aucune page de gestion. |
| EXI-ROL-04 | La réception et la remise des cadeaux sont réservées à l'accueil (`reception`) et à l'administrateur. |
| EXI-ROL-05 | La validation des familles est ouverte au validateur de familles (`validateFamily`), au validateur et à l'administrateur ; la validation des cadeaux au validateur et à l'administrateur. |
| EXI-ROL-06 | L'organisateur, poste à responsabilité, a accès à la gestion des familles (en plus des cartes, du suivi et des confirmations), mais pas aux pages réservées à l'administrateur. |
| EXI-ROL-07 | Les outils de développement (Dev Tools, CSS Showcase) n'existent pas en production (APP_ENV=production) : page introuvable et actions refusées, même pour l'administrateur. |
| EXI-ROL-03 | Il n'y a pas d'inscription publique : un compte est créé depuis l'invitation d'un administrateur, qui choisit l'adresse e-mail et les rôles. Le lien est valable 7 jours et une seule fois ; il peut être renvoyé (l'ancien lien ne fonctionne plus) ou révoqué. |
| EXI-ROL-08 | Le premier administrateur est créé par une commande sur le serveur. Le dernier administrateur ne peut ni perdre son rôle, ni supprimer son compte. |
| EXI-ROL-09 | Tout utilisateur peut ajouter des clés d'accès (passkeys) dans ses paramètres, après confirmation de son mot de passe, puis se connecter avec elles sans mot de passe. L'appareil vérifie toujours l'empreinte, le visage ou le code. Une clé supprimée ne permet plus de se connecter. |
| EXI-ROL-10 | L'administrateur et l'organisateur se connectent avec une clé d'accès ou un code de double authentification. Sans l'un ni l'autre, ils ne peuvent qu'en ajouter un ; s'ils en ont un, leur mot de passe seul ne donne accès à aucune page, pas même aux paramètres. En cas de perte de l'appareil, une commande sur le serveur le réinitialise. |
| EXI-ROL-13 | Le code de double authentification vient d'une application d'authentification ou d'un e-mail, au choix de l'utilisateur. Le code reçu par e-mail est valable 10 minutes, une seule fois, et le nombre d'essais et d'envois est limité. |
| EXI-ROL-14 | Une fois un code ou une clé d'accès accepté, l'appareil (navigateur) est mémorisé si « Se souvenir de moi » est coché à la connexion : ni code ni clé d'accès n'y est demandé pendant les 90 jours suivant chaque connexion. Si la case n'est pas cochée, le code ou la clé est redemandé à la connexion suivante. L'utilisateur voit ses appareils dans ses paramètres et peut les oublier ; ils le sont tous après un changement ou une réinitialisation du mot de passe. |
| EXI-ROL-11 | Le journal des actions admin enregistre chaque connexion (utilisateur, date, méthode, adresse IP) et chaque changement de rôles (auteur, utilisateur concerné, rôles ajoutés et retirés). |
| EXI-ROL-12 | Les pages envoient des en-têtes de sécurité : le navigateur refuse tout script ajouté dans une page, l'affichage du site dans un autre site et, après une visite en https, toute connexion non chiffrée. |

## Paramètres

| Exigence | Description |
|---|---|
| EXI-PAR-01 | L'administrateur règle les paramètres : communes autorisées (vérifiées), années consécutives, âge maximum, justificatif, formulaire en étapes, style des cartes, préfixe et longueur des codes, adresse de réponse, blocage des inscriptions. |
| EXI-PAR-02 | Les textes destinés aux familles (pages et e-mails) sont personnalisables ; un texte vide reprend le texte par défaut. |

## E-mails

| Exigence | Description |
|---|---|
| EXI-MAI-01 | E-mail « lien d'accès » : lien vers le formulaire et durée de validité de 4 jours. |
| EXI-MAI-02 | E-mail « correction » : motif du validateur et lien d'accès (voir EXI-LIE-03) pour modifier la demande. |
| EXI-MAI-03 | E-mail « refus définitif » : motif du validateur, sans lien vers le formulaire. |
| EXI-MAI-04 | E-mail « demande complète » : nom de la famille et enfants concernés. |
| EXI-MAI-05 | E-mail « cadeaux prêts » : nom de la famille, date et heure du créneau, adresse de retrait, rappels et coordonnées du responsable. |
| EXI-MAI-06 | Tous les e-mails ont l'adresse de réponse configurée et une version texte en plus de la version HTML. |

## Testabilité

| Exigence | Description |
|---|---|
| EXI-TST-01 | En local (`MAIL_MAILER=file`), les e-mails sont écrits dans un dossier (`.eml` et `.json`) au lieu d'être envoyés ; ce mode n'existe pas en production. |
| EXI-TST-02 | Les tests système créent leur propre administrateur, leurs familles et saisons, puis suppriment ces données et restaurent les paramètres et saisons d'origine. |

## Décisions

Décisions prises lors de la revue des exigences ; la documentation du dossier `_doc` a été mise à jour en conséquence.

1. **Code des enfants** : ce n'est pas un code aléatoire mais un compteur. La famille prend le prochain numéro disponible de la saison, l'enfant le prochain numéro disponible de sa famille (EXI-ETI-02, EXI-ETI-03).
2. **E-mails par famille** : à l'impression des cartes, un seul e-mail est envoyé par famille ; l'e-mail « cadeaux prêts » est lui aussi envoyé par famille (EXI-ETI-04, EXI-CON-03).
3. **Validation en deux processus** : les familles sont validées sur une page (`/admin/validation-familles`), les enfants sur une autre (`/admin/validation`) (EXI-VAF-01, EXI-VAE-01).
4. **Réception** : il faut saisir le numéro de famille exact pour afficher ses cadeaux ; un numéro partiel n'affiche pas les autres familles (EXI-REC-01).
5. **Remise** : la famille est recherchée par son nom de famille (EXI-REM-01).
6. **Zone géographique** : on utilise la liste des communes autorisées, et non des codes postaux (EXI-ELI-02).
7. **Rôles** : la réception revient à l'accueil (`reception`) et à l'administrateur ; un rôle « validateur de familles » existe (EXI-ROL-04, EXI-ROL-05).
8. **Gestion des familles** : l'organisateur est un poste assez haut pour avoir la vue des familles ; elle lui reste ouverte (EXI-ROL-06).
9. **Taille et pointure** : demandées uniquement pour certains cadeaux (EXI-FOR-07).
