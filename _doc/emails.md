# Spécification des e-mails

Ce document décrit tous les e-mails envoyés par l'application **Sapin Solidaire**.

---

## Principes généraux

- **Langue** : Tous les e-mails sont rédigés en français avec un langage simple et accessible
- **Format** : HTML avec design convivial et accessible
- **Envoi** : Asynchrone via queue (base de données)
- **Adresse de réponse** : Configurable dans les paramètres du site (`reply_to_email`)
- **Limite de débit** : 1 e-mail par 5 secondes (configurable via `.env`)

---

## Liste des e-mails

### 1. Lien d'accès au formulaire

**Déclencheur** : La famille entre son adresse e-mail sur la page d'accueil

**Destinataire** : La famille

**Objet** : Votre demande de cadeau - Sapin Solidaire

**Contenu** :

```
Bonjour,

Vous avez demandé à accéder au formulaire de demande de cadeau.

Cliquez sur le lien ci-dessous pour continuer votre demande :

[Accéder au formulaire]

Ce lien est valable pendant 4 jours.

Si vous n'êtes pas à l'origine de cette demande, vous pouvez ignorer cet e-mail.

Cordialement,
L'équipe Sapin Solidaire
```

**Variables** :
- Lien : `/cadeau/{token}`

**Notes** :
- Le token expire 4 jours après la dernière demande (une nouvelle demande renvoie le même lien et repousse l'expiration)
- Soumis à la limite de débit configurée

---

### 2. Demande de correction (refus temporaire)

**Déclencheur** : Un validateur refuse une demande familiale ou enfant avec demande de correction

**Destinataire** : La famille

**Objet** : Votre demande nécessite une correction - Sapin Solidaire

**Contenu** :

```
Bonjour,

Nous avons examiné votre demande de cadeau et nous avons besoin que vous apportiez une correction.

Motif :
{commentaire_du_validateur}

Cliquez sur le lien ci-dessous pour modifier votre demande :

[Modifier ma demande]

Si vous avez des questions, n'hésitez pas à nous contacter.

Cordialement,
L'équipe Sapin Solidaire
```

**Variables** :
- `{commentaire_du_validateur}` : Le motif de refus saisi par le validateur
- Lien : `/cadeau/{nouveau_token}`

**Notes** :
- Un nouveau token est généré pour permettre l'accès au formulaire
- Le statut de la demande/enfant est "Refusé"

---

### 3. Refus définitif

**Déclencheur** : Un validateur refuse définitivement une demande familiale ou enfant

**Destinataire** : La famille

**Objet** : Information concernant votre demande - Sapin Solidaire

**Contenu** :

```
Bonjour,

Nous avons examiné votre demande de cadeau et nous sommes dans le regret de vous informer que nous ne pouvons pas y donner suite.

Motif :
{commentaire_du_validateur}

Nous vous remercions de votre compréhension.

Si vous pensez qu'il s'agit d'une erreur, vous pouvez nous contacter.

Cordialement,
L'équipe Sapin Solidaire
```

**Variables** :
- `{commentaire_du_validateur}` : Le motif de refus définitif saisi par le validateur

**Notes** :
- Le statut de la demande/enfant est "Refusé définitivement"
- La famille ne peut plus modifier cette demande

---

### 4. Demande complète (impression des cartes)

**Déclencheur** : L'organisateur génère le PDF des cartes ; toutes les cartes de la famille sont imprimées

**Destinataire** : La famille (un seul e-mail par famille, jamais renvoyé, même en cas de réimpression)

**Objet** : Votre demande est complète - {site}

**Contenu** : nom de la famille, liste des enfants concernés, texte personnalisable, coordonnées du responsable de la saison

**Notes** :
- La date d'envoi est enregistrée dans `gift_requests.request_complete_email_sent_at`

---

### 5. Cadeaux prêts (confirmation de réception et créneau)

**Déclencheur** : Un organisateur envoie les confirmations aux familles dont les cadeaux sont imprimés ou reçus (page `/admin/convocations` ; un cadeau imprimé pas encore réceptionné est considéré comme reçu)

**Destinataire** : La famille (un seul e-mail par famille, et non par enfant)

**Objet** : Les cadeaux sont prêts ! - {site}

**Contenu** : nom de la famille, message mis en évidence (personnalisable, « Les cadeaux sont prêts ! » par défaut), date et heure du créneau de retrait attribué, adresse de retrait (avec lien de carte et d'agenda), rappels (pièce d'identité, grand sac), coordonnées du responsable (nom, téléphone, e-mail)

**Notes** :
- Les créneaux sont attribués automatiquement selon les plages horaires, la durée d'un créneau et la limite de familles par créneau de la saison, aux familles prises dans un ordre aléatoire
- La date d'envoi est enregistrée dans `children.confirmation_email_sent_at`
- Les codes des enfants sont des numéros (préfixe + numéro de famille + « / » + numéro de l'enfant), attribués à l'impression des cartes

---

### 6. Invitation à la nouvelle saison

**Déclencheur** : L'administrateur envoie l'invitation depuis la page Relances (onglet « Nouvelle saison »), une fois la saison ouverte

**Destinataire** : Les familles sélectionnées parmi celles de la saison précédente qui peuvent encore recevoir un cadeau (âge des enfants, années consécutives, famille ni exclue ni déjà inscrite)

**Objet** : Les inscriptions sont ouvertes - {site}

**Contenu** : textes personnalisables (sujet, introduction, conclusion ; `{famille}` et `{saison}` disponibles), bouton vers le formulaire

**Variables** :
- Lien : `/cadeau/{token}`, valable 4 jours à partir de l'envoi

---

## Récapitulatif

| E-mail | Déclencheur | Statut associé |
|--------|-------------|----------------|
| Lien d'accès | Saisie e-mail famille | - |
| Invitation à la nouvelle saison | Envoi par administrateur | - |
| Demande de correction | Refus par validateur | `rejected` |
| Refus définitif | Refus définitif par validateur | `rejected_final` |
| Demande complète | Impression des cartes (une fois par famille) | `printed` |
| Cadeaux prêts | Envoi par organisateur (une fois par famille) | `printed`, `received` |

---

## Configuration technique

### Variables d'environnement

```env
# Limite de débit pour l'envoi d'e-mails (en secondes)
MAIL_RATE_LIMIT_SECONDS=5

# Configuration SMTP standard Laravel
MAIL_MAILER=smtp
MAIL_HOST=
MAIL_PORT=587
MAIL_USERNAME=
MAIL_ENCRYPTION=tls
MAIL_FROM_ADDRESS=
MAIL_FROM_NAME="${APP_NAME}"
```

### Paramètres du site

| Paramètre | Description |
|-----------|-------------|
| `reply_to_email` | Adresse de réponse pour tous les e-mails |
| `site_name` | Nom affiché dans les e-mails |

---

## Notes de développement

- Utiliser les classes Laravel Mailable pour chaque type d'e-mail
- Implémenter `ShouldQueue` pour l'envoi asynchrone
- Les templates Blade doivent être dans `resources/views/emails/`
- Prévoir une version texte brut en plus de la version HTML
