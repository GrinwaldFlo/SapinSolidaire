# Sapin solidaire

## Présentation générale

Sapin solidaire est une application web destinée à gérer la distribution de cadeaux aux familles ayant peu de moyens.

Elle est composée de deux parties distinctes :

- **Interface familiale** : Les familles remplissent leur demande de cadeaux. L'interface doit être la plus simple possible et sera accessible à la racine `/`. Elle doit être optimisée pour les appareils mobiles.
- **Interface d'administration** : Accessible via `/admin`, elle permet aux membres du personnel de gérer les cadeaux et les demandes. Les utilisateurs administrateurs auront des rôles distincts avec des permissions différentes.

### Principes généraux

- Toutes les interfaces destinées aux familles ainsi que les e-mails doivent utiliser un langage très simple et accessible.
- Aucun bouton de connexion ou d'inscription ne doit apparaître sur la page d'accueil (destinée aux familles). Ces boutons seront exclusivement sur la page `/admin`.

## Configuration technique

### Stack technologique

- **PHP** : 8.2 ou supérieur
- **Base de données** : MariaDB
- **Gestion des e-mails** : Système d'envoi asynchrone (mise en queue)

### Framework et outils

- **Framework** : Laravel (version minimale). Le starter kit est fourni et peut être modifié selon les besoins.
- **Frontend** : Laravel Livewire
- **PDF** : DomPDF (avec marges d'environ 1cm)
- **Internationalisation** : Toutes les interfaces doivent être en français uniquement.
- **Code** : Tout le code source (variables, commentaires, etc.) doit être écrit en anglais.
- **Email queue** : Database
- **Email templates** : HTML avec design convivial et accessible

### Paramètres applicatifs

L'application disposera d'une interface de configuration accessible par les administrateurs pour gérer les paramètres suivants :
- Nombre maximum d'années consécutives de demande de cadeaux (défaut : 3)
- Liste des communes autorisées (format : liste séparée par des virgules, noms vérifiés avec l'API de la Poste)
- Texte d'introduction (affiché aux familles)
- Limite de débit pour l'envoi d'e-mails de demande initial (défaut : 1 e-mail par 5 secondes, configurable via `.env`)

## Workflow famille

### Accès à l'application

**Cas 1 : Une saison est active**
- L'accès au formulaire de demande est possible

**Cas 2 : Aucune saison n'est actuellement active mais une saison future existe**
- Un message affiche la date de la prochaine saison avec une invitation à revenir
- Les familles ne peuvent pas accéder au formulaire

**Cas 3 : Aucune saison n'existe ou n'est programmée**
- Un message invite les familles à revenir plus tard
- Les familles ne peuvent pas accéder au formulaire

### Processus de demande de cadeau

1. Le membre de la famille accède à la page d'accueil `/`
2. Le système valide qu'une saison est actuellement active selon les dates définies
3. L'utilisateur entre son adresse e-mail
4. Un e-mail est envoyé contenant un lien sécurisé au format `/cadeau/XXX`
   - `XXX` : token unique permettant de valider l'authenticité de l'adresse e-mail (valide 4 jours après la dernière demande)
5. La famille clique sur le lien reçu et accède au formulaire de demande. Le token est validé
6. **Vérification des conditions d'éligibilité** : Les conditions suivantes s'affichent une à une et doivent être acceptées
   - La famille ne peut pas demander des cadeaux plus de N années consécutives (N est configurable, défaut : 3)
   - La famille doit habiter dans l'une des communes autorisées
7. Une fois les conditions acceptées, le formulaire principal s'affiche
- L'adresse e-mail est affichée mais non modifiable
- Si l'e-mail existe dans la base de données, les informations de base sont préremplies et restent modifiables
- Seules les données des enfants pour l'année en cours sont affichées
- Si une demande a déjà été soumise pour cette saison, un message indique que la famille consulte ou modifie sa demande existante

### Formulaire d'information familiale

8. La famille complète les informations de base : Nom, Prénom, Adresse, Code postal, Ville, Téléphone
9. La famille indique le nombre d'enfants qui doivent recevoir un cadeau
10. Pour chaque enfant, les informations suivantes sont demandées :
    - Prénom
    - Genre
    - Année de naissance
    - Cadeau souhaité (liste prédéfinie avec autocomplétion, ou saisie libre)
    - Taille (en cm) et pointure : demandées uniquement pour certains cadeaux (mots-clés configurables, par exemple vélo pour la taille, chaussures pour la pointure) ; le champ s'affiche alors automatiquement et devient obligatoire

### Validation et sauvegarde

11. Une fois tous les champs complétés, la famille peut soumettre sa demande
12. Le système effectue une validation complète :
- Vérification que le numéro de téléphone est valide en utilisant la bibliothèque `libphonenumber` (giggsey/libphonenumber-for-php). Le numéro est stocké au format E.164
- Validation de l'adresse via l'API Swiss Post Address Database. Si l'API n'est pas disponible, l'adresse est acceptée sans avertissement pour la famille et les administrateurs reçoivent un e-mail d'alerte (au maximum un par 24 heures). Si la validation échoue, un message invite la famille à corriger son adresse
- Vérification que tous les champs obligatoires sont remplis
13. Les données de la famille sont sauvegardées en base de données
14. Les données de chaque enfant sont sauvegardées avec :
    - Lien vers la famille et à la saison en cours
    - **Limitation** : Une seule demande par famille par saison
    - **Modification** : 
    - Les informations familiales peuvent être modifiées à tout moment
    - Les préférences de cadeaux des enfants peuvent être modifiées uniquement si le statut de l'enfant est "À valider", "Refusé" ou "Validé"
    - **Réinitialisation du statut** : Lorsqu'une famille modifie sa demande ou les informations d'un enfant, le statut concerné revient automatiquement à "À valider"
      - Après la date limite de modification, une famille peut consulter sa demande mais ne peut plus la modifier (message explicatif affiché)
    - **Statut initial** : "À valider" (pour les informations familiales et chaque enfant)
    - **Numéro et code** : aucun code n'est attribué à l'enregistrement ; le numéro de famille et le code de chaque enfant sont attribués à l'impression des cartes (voir « Génération des étiquettes »)

## Workflow personnel (staff)

### Principes généraux

- La gestion des utilisateurs personnel est basée sur le système d'authentification fourni par Laravel Starter Kit
- Toutes les données affichées sont liées à la saison en cours, sauf indication contraire
- Par défaut, toutes les pages n'affichent que les données de la saison active

### Gestion des paramètres du site

**Accessible par** : Admin

Les paramètres suivants sont modifiables depuis l'interface:

- Nom du site
- Liste des code postaux autorisé à demander un cadeau
- Nombre d'année où une famille a le droit de demander des cadeaux.
- Texte d'introduction (affiché aux familles)
- Adresse de réponse aux emails
- Style PDF des cartes

Une page dédiée "Gestion des cadeaux" permet de gérer:

- Liste de propositions de cadeaux (champ texte multi-ligne)
- Restrictions de cadeaux (cadeaux interdits)
- Cadeaux avec pointure (mots-clés qui rendent la pointure obligatoire)
- Cadeaux avec taille (mots-clés qui rendent la taille obligatoire)

### Gestion des rôles et permissions

**Rôles disponibles**
- **Visiteur** : Aucune permission (rôle par défaut pour les nouvelles inscriptions)
- **Validateur de familles** : Peut valider les familles (page de validation des familles)
- **Validateur** : Peut valider les familles et les cadeaux des enfants
- **Organisateur** : Poste à responsabilité : imprime les étiquettes, suit les enfants, envoie les confirmations et a la vue des familles
- **Accueil** : Enregistre la réception des cadeaux et leur remise aux familles
- **Admin** : Accès complet, gestion des saisons et des rôles

**Attribution des rôles**
- Un utilisateur peut avoir plusieurs rôles simultanément
- Les permissions sont cumulatives (chaque rôle ajoute ses permissions)

### Inscription du personnel

- Il n'y a pas d'inscription publique : un **Admin** invite chaque personne depuis la page Utilisateurs, avec son adresse e-mail et ses rôles
- La personne reçoit un lien valable 7 jours et une seule fois, où elle choisit son nom et son mot de passe
- Le premier **Admin** est créé sur le serveur avec `php artisan users:create-admin`
- Le dernier **Admin** ne peut ni perdre son rôle, ni supprimer son compte

### Gestion des saisons

**Accessible par** : Admin

L'interface permet de créer et modifier les saisons.

**Champs d'une saison**
- Nom (obligatoire)
- Date de début (obligatoire)
- Date de fin (obligatoire)
- Date limite de modification (après laquelle les familles ne peuvent plus modifier leur demande)
- Date depuis laquelle le cadeau peut être cherché
- Adresse où venir chercher le cadeau
- Limite de familles par créneau
- Durée d'un créneau (en minutes)
- Plages horaires de récupération (multiples entrées avec date/heure de début et fin)
- Nom du responsable
- Téléphone du responsable
- E-mail du responsable

**Règles**
- Les dates des saisons ne doivent pas se chevaucher
- Une seule saison peut être active à la fois

**Archivage des données**
- Les données de toutes les saisons (familles, enfants, demandes) sont conservées indéfiniment pour les statistiques et le suivi

### Validation des demandes

La validation se fait en deux processus séparés, sur deux pages :

1. **Validation des familles** (`/admin/validation-familles`, validateur de familles, validateur ou admin) : la famille (coordonnées, justificatif de domicile, doublons potentiels) est validée, renvoyée en correction ou refusée définitivement.
2. **Validation des cadeaux** (`/admin/validation`, validateur ou admin) : seules les familles déjà validées apparaissent ; chaque enfant en attente est validé, renvoyé en correction ou refusé. Les commentaires des enfants sont réunis dans un seul e-mail de correction.

Chaque page affiche :
- Le nombre de familles (et d'enfants) en attente
- La prochaine famille à traiter
- La date du dernier changement de statut est enregistrée pour chaque action
- Une fois l'action effectuée, affiche la famille suivante

**Actions disponibles (pour la famille sur la première page, pour chaque enfant sur la seconde)**

#### Valider
- Change le statut à **Validé**

#### Refuser (correction demandée)
1. L'interface demande un commentaire expliquant le motif du refus
2. Le statut change à **Refusé** en base de données
3. Un e-mail est envoyé à la famille l'invitant à corriger les informations avec un lien pour remodifier

#### Refuser définitivement
1. L'interface demande un commentaire expliquant le motif du refus
2. Le statut change à **Refusé définitivement** en base de données
3. Un e-mail est envoyé à la famille pour l'informer du refus définitif

### Génération des étiquettes

**Accessible par** : Organisateur

L'interface génère un PDF multi-page contenant les étiquettes de cadeaux.

**Format d'impression**
- Format A4
- 8 étiquettes par page (disposition 2×4)
- Les enfants sont triés par date de validation

**Contenu de chaque étiquette**
- Prénom de l'enfant (masqué si la demande est anonyme)
- Cadeau demandé
- Taille et pointure (si applicable)
- Code de l'enfant
- Âge de l'enfant

**Numéros et codes**
- Les numéros sont des compteurs, pas des codes aléatoires : à l'impression, la famille reçoit le prochain numéro disponible de la saison, et chaque enfant le prochain numéro disponible dans sa famille
- Code de l'enfant : préfixe + numéro de famille complété de zéros + « / » + numéro de l'enfant (par exemple `Y0012/2`)
- Un numéro attribué ne change plus : une réimpression garde le même code

**Changement de statut et e-mail**
- Une fois le PDF généré, le statut de l'enfant change de **Validé** à **Imprimé**
- Un seul e-mail « demande complète » est envoyé par famille, lorsque toutes ses cartes sont imprimées

### Validation de la réception des cadeaux

**Accessible par** : Accueil, Admin

L'interface permet de confirmer qu'un cadeau a été reçu.

**Affichage**
- Il faut saisir le numéro de famille exact (clavier numérique sur mobile) : aucune liste complète n'est affichée et la recherche est exacte (saisir « 1 » n'affiche pas les familles 10 à 19)
- Liste des enfants de cette famille avec le statut **Imprimé**
- Affiche le prénom et le code de l'enfant
- Clic possible sur chaque enfant pour voir tous les détails du cadeau et ses informations
- **Important** : Les données personnelles de la famille ne sont pas affichées

**Action**
- Un bouton permet de passer le statut de **Imprimé** à **Reçu**

### Remise des cadeaux

**Accessible par** : Accueil, Admin

Cette interface permet d'enregistrer la remise effective des cadeaux aux familles.

**Affichage**
- Recherche de la famille par son nom de famille
- Liste des familles ayant des cadeaux au statut **Reçu**
- Pour la famille choisie : prénom, code, année de naissance et cadeau de chaque enfant

**Action**
- Bouton « Remis » par enfant, ou « Tout remettre » (avec confirmation)
- Le statut change de **Reçu** à **Donné**

### Suivi des enfants

**Accessible par** : Organisateur

L'interface affiche une liste complète de tous les enfants pour surveiller leurs statuts.

**Fonctionnalités**
- Permet de sélectionner une saison (affichage de la saison en cours par défaut)
- Filtrage par statut pour afficher un workflow spécifique
- Bouton **Modifier** pour chaque ligne permettant de corriger les informations

**Note** : Cette page est la seule qui dispose d'un sélecteur de saison. Toutes les autres pages affichent par défaut la saison active.

### Convocations (envoi des confirmations de réception)

**Accessible par** : Organisateur

**Page** : `/admin/confirmations`

Cette interface permet de notifier les familles de la réception de leurs cadeaux et de gérer les créneaux de récupération.

**Nouveaux paramètres de saison**
- Limite de familles par créneau
- Durée d'un créneau (en minutes)
- Plages horaires de récupération (multiples entrées avec date/heure de début et date/heure de fin)
- Nom, téléphone et e-mail du responsable

**Affichage**
- Liste triée par créneau (familles sans créneau en dernier, puis par numéro de famille) de toutes les familles ayant des enfants avec le statut **Imprimé** ou **Reçu** (un cadeau imprimé pas encore réceptionné est considéré comme reçu : la famille l'aura de toute façon)
- Numéro de famille
- Nombre d'enfants par famille (statut **Imprimé** ou **Reçu**)
- Date de récupération et heure de début/fin du créneau assigné
- Date d'envoi du dernier e-mail de confirmation (si applicable)
- Avertissement si le nombre de créneaux est insuffisant pour toutes les familles

**Actions**
- Attribution automatique d'un créneau aux familles qui n'en ont pas (à l'ouverture de la page) : les familles sont prises dans un ordre aléatoire, chaque créneau est rempli jusqu'à la limite de familles avant de passer au suivant
- Bouton pour recalculer tous les créneaux (avec confirmation), masqué (et recalcul refusé) dès qu'un e-mail de confirmation a été envoyé pour la saison ; les nouvelles familles reçoivent toujours un créneau libre à l'ouverture de la page
- Bouton pour prévisualiser l'e-mail qui sera envoyé
- Bouton pour envoyer un e-mail à toutes les familles avec des enfants au statut **Imprimé** ou **Reçu**
- La date et l'heure d'envoi sont enregistrées en base de données

**Contenu de l'email**
L'email est envoyé par famille (et non par enfant) et contient les informations suivantes :

- Nom de la famille
- Date et heure du créneau assigné
- Adresse de retrait
- Rappel d'apporter une pièce d'identité et un grand sac
- Coordonnées du responsable (nom, téléphone, e-mail)

### Gestion des familles

**Accessible par** : Organisateur

L'interface permet de lister et gérer toutes les familles.

**Fonctionnalités**
- Affichage du nombre d'enfants demandés par la famille pour chaque saison
- Permettre la modification des données
