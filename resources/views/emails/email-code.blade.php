<x-email.alert-layout :site-name="$siteName">
    <p>Bonjour,</p>

    <p>Voici votre code de connexion :</p>

    <p class="code">{{ $code }}</p>

    <p>Il est valable {{ $validityMinutes }} minutes et ne fonctionne qu'une fois, dans le navigateur où vous l'avez demandé.</p>

    <p><strong>Ne communiquez ce code à personne.</strong> Si vous ne l'avez pas demandé, quelqu'un connaît peut-être votre mot de passe : changez-le.</p>
</x-email.alert-layout>
