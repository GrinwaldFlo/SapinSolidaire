<x-layouts::auth>
    <div class="flex flex-col gap-6">
        @if($invitation)
            <x-auth-header title="Créer votre compte" description="Choisissez votre nom et votre mot de passe" />

            <form method="POST" action="{{ route('invitation.store', $token) }}" class="flex flex-col gap-6">
                @csrf

                <flux:input name="email" label="Adresse e-mail" :value="$invitation->email" type="email" disabled autocomplete="username" />

                <flux:input name="name" label="Nom" :value="old('name')" type="text" required autofocus autocomplete="name" placeholder="Prénom et nom" />

                <flux:input name="password" label="Mot de passe" type="password" required autocomplete="new-password" viewable />

                <flux:input name="password_confirmation" label="Confirmer le mot de passe" type="password" required autocomplete="new-password" viewable />

                <flux:button type="submit" variant="primary" class="w-full" data-test="accept-invitation-button">
                    Créer mon compte
                </flux:button>
            </form>
        @else
            <x-auth-header title="Invitation non valable" description="Ce lien a expiré, a déjà été utilisé ou a été annulé. Demandez une nouvelle invitation à un administrateur." />

            <flux:link class="text-center text-sm" :href="route('login')">Se connecter</flux:link>
        @endif
    </div>
</x-layouts::auth>
