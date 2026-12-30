{{-- New season tab of the Reminders page ($invitations: NewSeasonInvitation lines, families of the previous season) --}}
@php($previousSeason = $activeSeason->previousWithRequests())
<div class="notice-info">
    <p class="notice-text">Familles ayant fait une demande (quel que soit son statut) lors de la saison précédente{{ $previousSeason ? " ({$previousSeason->name})" : '' }}, à inviter à demander un cadeau pour la saison « {{ $activeSeason->name }} ».
Une famille ne peut pas être invitée si elle est déjà inscrite cette saison, exclue, si elle a atteint la limite d'années consécutives ou si aucun de ses enfants inscrits lors de la saison précédente n'a encore l'âge de recevoir un cadeau ({{ \App\Models\Setting::getMaxChildAge() }} ans au maximum au 31.12.{{ now()->year }}).
L'invitation contient un lien d'accès personnel, valable {{ \App\Models\EmailToken::VALIDITY_DAYS }} jours à partir de l'envoi (texte modifiable dans Textes : « E-mail : invitation à la nouvelle saison »). « Tout cocher » ne prend pas les familles déjà invitées cette saison.</p>
</div>

@if($this->accessLinkBlockedMessage)
    <div class="notice-warning">
        <p class="notice-title">Les nouvelles demandes ne sont pas possibles, aucune invitation ne peut être envoyée.</p>
        <p class="notice-text">@linkify($this->accessLinkBlockedMessage)</p>
    </div>
@endif

<div class="selection-bar">
    <span class="text-muted">{{ $selectedInvitationCount }} famille(s) sélectionnée(s) sur {{ $invitableCount }} pouvant être invitée(s)</span>
    <button
        type="button"
        class="btn-confirm"
        wire:click="sendNewSeasonInvitations"
        wire:confirm="Envoyer l'invitation à {{ $selectedInvitationCount }} famille(s) ?"
        wire:loading.attr="disabled"
        @disabled($selectedInvitationCount === 0 || ! $this->can_send_access_links)
    >
        Envoyer l'invitation
    </button>
</div>

<section class="page-stack">
    <div class="table-container">
        <table class="table-full">
            <thead class="table-head">
                <tr>
                    <th class="table-header-checkbox">
                        <input type="checkbox" class="checkbox-input" title="Tout cocher"
                            wire:click="toggleAll('{{ \App\Livewire\Admin\Reminders::LIST_NEW_SEASON }}')"
                            @checked($allInvitationsSelected) @disabled($waitingInvitationCount === 0)>
                    </th>
                    <th class="table-header">Famille</th>
                    <th class="table-header">E-mail</th>
                    <th class="table-header">Enfants (saison précédente)</th>
                    <th class="table-header">Peut être invitée</th>
                    <th class="table-header">Dernière invitation</th>
                </tr>
            </thead>
            <tbody class="table-divider">
                @forelse($invitations as $invitation)
                    <tr wire:key="new-season-family-{{ $invitation->family->id }}">
                        <td class="table-cell-checkbox">
                            <input type="checkbox" class="checkbox-input" value="{{ $invitation->family->id }}" wire:model.live="selectedFamilyIds"
                                @disabled(! $invitation->canBeInvited()) @if(! $invitation->canBeInvited()) title="{{ $invitation->blockedReason() }}" @endif>
                        </td>
                        <td class="table-cell">{{ $invitation->family->last_name }} {{ $invitation->family->first_name }}</td>
                        <td class="table-cell">
                            <x-admin.contact.email :email="$invitation->family->email" />
                        </td>
                        <td class="table-cell-muted">
                            @forelse($invitation->children as $child)
                                <div>{{ $child->first_name }} ({{ $child->formatted_age }})</div>
                            @empty
                                —
                            @endforelse
                        </td>
                        <td class="table-cell-muted">
                            {{ $invitation->canBeInvited() ? 'Oui' : 'Non' }}
                            @if(! $invitation->canBeInvited())
                                <div class="cell-subtext">{{ $invitation->blockedReason() }}</div>
                            @endif
                        </td>
                        <td class="table-cell-muted">{{ $invitation->lastInvitedAt ? \App\Support\LocalTime::format($invitation->lastInvitedAt, 'd/m/Y H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="table-empty">Aucune famille lors d'une saison précédente</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
