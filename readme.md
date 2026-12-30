# Sapin Solidaire

Sapin Solidaire est une application web qui aide une association à offrir des cadeaux de Noël aux enfants de familles ayant peu de moyens. Elle accompagne l'équipe du début à la fin de la saison : inscription des familles, validation des demandes, impression des cartes cadeaux, réception des cadeaux et remise aux familles.

**📖 [Consulter le guide illustré complet](https://sapinsolidaire.grinwald.net/guide/)** : une saison entière, étape par étape, avec des captures d'écran.

## Déroulement d'une saison

1. **Demande** : la famille saisit son adresse e-mail, reçoit un lien personnel et remplit sa demande depuis son téléphone ou un ordinateur, sans créer de compte.
2. **Validation** : l'équipe vérifie la famille, puis le cadeau demandé pour chaque enfant. Elle peut accepter, demander une correction ou refuser.
3. **Cartes cadeaux** : une carte numérotée est imprimée en PDF pour chaque enfant.
4. **Réception** : les cadeaux apportés sont enregistrés à leur arrivée.
5. **Convocation** : chaque famille reçoit par e-mail la date et l'heure de son retrait.
6. **Remise** : les cadeaux sont remis aux familles et le suivi montre ceux qui restent à retirer.

L'application propose aussi des relances par e-mail, la détection des familles inscrites en double, des statistiques par saison et la personnalisation des textes et des réglages.

## Rôles

| Rôle | Tâche principale |
|---|---|
| Famille | Faire et corriger sa demande, sans compte |
| Validateur de familles | Vérifier les familles |
| Validateur | Vérifier les cadeaux demandés |
| Organisateur | Imprimer les cartes, suivre les demandes, convoquer les familles |
| Accueil | Enregistrer l'arrivée et la remise des cadeaux |
| Administrateur | Gérer les saisons, les utilisateurs, les textes et les réglages |

Les membres de l'équipe sont invités par un administrateur : il n'y a pas d'inscription publique.

## Documentation

| Document | Contenu |
|---|---|
| [Guide illustré](https://sapinsolidaire.grinwald.net/guide/) | Utilisation de l'application, pour les familles et l'équipe |
| [Installation](_doc/installation.md) (en anglais) | Installation sur un hébergement partagé, mises à jour et développement |
| [Description fonctionnelle](_doc/implementation.md) | Fonctionnement détaillé de l'application |
| [Exigences](_doc/exigences.md) | Liste des exigences, vérifiées par les tests système |
| [Rapport des tests système](https://sapinsolidaire.grinwald.net/rapport-tests/) | Dernier rapport publié : parcours testés, exigences vérifiées et captures d'écran |
| [Guide technique](CLAUDE.md) (en anglais) | Architecture, règles métier et conventions du code |

## Technique

L'application utilise PHP 8.4, Laravel 13, Livewire 4 et Tailwind CSS 4. Les e-mails partent par une file d'attente, qui doit être active pour qu'ils soient envoyés.

Une fois le projet installé :

| Commande | Effet |
|---|---|
| `composer run dev` | Lance le serveur, la file d'attente et Vite |
| `composer test` | Vérifie le style du code et lance les tests |
| `composer test:system` | Joue le parcours complet dans un navigateur (environnement local uniquement) |
| `composer guide` | Régénère le guide illustré |
