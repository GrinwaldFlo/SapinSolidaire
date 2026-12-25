<x-email.alert-layout :site-name="$siteName">
    <p>Bonjour,</p>

    <div class="alert-box">
        Le service d'adresses de la Poste suisse n'a pas pu vérifier l'adresse d'une famille le <strong>{{ $failedAt }}</strong>.<br>
        Cause : <strong>{{ $reason }}</strong>
    </div>

    <p>Les familles peuvent continuer à remplir leur demande et ne voient aucun message, mais tant que le problème dure,
        <strong>leurs adresses sont acceptées sans vérification</strong>. Contrôlez l'adresse des demandes récentes lors de la validation des familles.</p>

    <p>Si le problème persiste, transmettez cet e-mail à la personne qui gère le serveur : les détails sont dans le journal de l'application.</p>

    <p>Vous recevrez au maximum une alerte toutes les {{ $intervalHours }} heures.</p>
</x-email.alert-layout>
