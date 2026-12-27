<x-email.alert-layout :site-name="$siteName">
    <p>Bonjour,</p>

    <div class="alert-box">
        <strong>{{ $requestCount }} demandes de liens d'accès</strong> ont été reçues en moins de {{ $windowMinutes }} minutes,
        ce qui ressemble à une attaque automatisée (robots depuis plusieurs adresses IP).
    </div>

    <p>Par sécurité, l'envoi de liens d'accès depuis la page d'accueil est suspendu jusqu'au <strong>{{ $blockedUntil }}</strong>.
        Les familles ayant déjà reçu un lien peuvent continuer à l'utiliser.</p>

    <p>Le blocage est levé automatiquement. Si l'attaque continue, il sera relancé et vous recevrez une nouvelle alerte.</p>
</x-email.alert-layout>
