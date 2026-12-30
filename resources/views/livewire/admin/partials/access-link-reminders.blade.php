{{-- Access link reminders tab of the Reminders page ($accessLinks: UnusedAccessLink lines) --}}
<div class="notice-info">
    <p class="notice-text">Adresses e-mail ayant demandé un lien d'accès depuis le début de la saison, sans avoir enregistré de demande (familles exclues ou ayant atteint la limite d'années consécutives non listées).
La relance envoie le lien d'accès, valable {{ \App\Models\EmailToken::VALIDITY_DAYS }} jours à partir de l'envoi (texte modifiable dans Textes : « E-mail : relance du lien d'accès »).
« Lien ouvert » n'est connu que pendant la validité du lien ({{ \App\Models\EmailToken::VALIDITY_DAYS }} jours après la dernière demande) : au-delà, il est « Inconnu ». Une adresse dont le lien est ouvert est en train de remplir le formulaire et ne peut pas être relancée, ni une adresse relancée il y a moins de {{ \App\Services\UnusedAccessLink::RECENT_REMINDER_MINUTES }} minutes.</p>
</div>

@if($this->accessLinkBlockedMessage)
    <div class="notice-warning">
        <p class="notice-title">Les nouvelles familles ne peuvent pas s'inscrire, aucune relance ne peut être envoyée.</p>
        <p class="notice-text">@linkify($this->accessLinkBlockedMessage)</p>
    </div>
@endif

<div class="selection-bar">
    <span class="text-muted">{{ $selectedAccessLinkCount }} adresse(s) sélectionnée(s)</span>
    <button
        type="button"
        class="btn-confirm"
        wire:click="sendAccessLinkReminders"
        wire:confirm="Envoyer un nouveau lien d'accès aux adresses sélectionnées ?"
        wire:loading.attr="disabled"
        @disabled($selectedAccessLinkCount === 0 || ! $this->can_send_access_links)
    >
        Envoyer la relance
    </button>
</div>

<section class="page-stack">
    <div class="table-container">
        <table class="table-full">
            <thead class="table-head">
                <tr>
                    <th class="table-header-checkbox">
                        <input type="checkbox" class="checkbox-input" title="Tout cocher"
                            wire:click="toggleAll('{{ \App\Livewire\Admin\Reminders::LIST_ACCESS_LINKS }}')"
                            @checked($allAccessLinksSelected) @disabled($accessLinks->isEmpty())>
                    </th>
                    <th class="table-header">E-mail</th>
                    <th class="table-header">Famille connue</th>
                    <th class="table-header">Dernier lien demandé</th>
                    <th class="table-header">Lien ouvert</th>
                    <th class="table-header">Dernière relance</th>
                </tr>
            </thead>
            <tbody class="table-divider">
                @forelse($accessLinks as $link)
                    <tr wire:key="reminder-link-{{ md5($link->email) }}">
                        <td class="table-cell-checkbox">
                            <input type="checkbox" class="checkbox-input" value="{{ $link->email }}" wire:model.live="selectedEmails"
                                @disabled(! $link->canBeReminded()) @if(! $link->canBeReminded()) title="{{ $link->reminderBlockedReason() }}" @endif>
                        </td>
                        <td class="table-cell">
                            <x-admin.contact.email :email="$link->email" />
                        </td>
                        <td class="table-cell-muted">
                            {{ $link->family && trim($link->family->full_name) !== '' ? $link->family->full_name : '—' }}
                        </td>
                        <td class="table-cell-muted">
                            {{ \App\Support\LocalTime::format($link->lastRequestedAt, 'd/m/Y H:i') }}
                            @if($link->requestCount > 1)
                                <div class="cell-subtext">{{ $link->requestCount }} demandes de lien</div>
                            @endif
                        </td>
                        <td class="table-cell-muted">{{ $link->linkStatusLabel() }}</td>
                        <td class="table-cell-muted">{{ $link->lastReminderAt ? \App\Support\LocalTime::format($link->lastReminderAt, 'd/m/Y H:i') : '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="table-empty">Aucun lien demandé sans demande enregistrée</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
