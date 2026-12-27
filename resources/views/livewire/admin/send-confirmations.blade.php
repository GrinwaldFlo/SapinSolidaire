<div class="space-y-4" wire:poll.{{ \App\Livewire\Admin\SendConfirmations::REFRESH_SECONDS }}s="refreshList">
    <x-admin.family-modal :showFamilyModal="$showFamilyModal" :selectedFamily="$selectedFamily" />

    @if(session()->has('message'))
    <div class="notice-success">
        {{ session('message') }}
    </div>
    @endif
    @if(session()->has('error'))
    <div class="notice-error">
        {{ session('error') }}
    </div>
    @endif
    @if(!$activeSeason)
    <h1 class="section-title">Convocations</h1>
    <div class="notice-warning"> Aucune saison n'est actuellement active.
    </div>
    @else
    @if(!$hasEnoughSlots)
    <div class="notice-error">
        ⚠️ <strong>Attention :</strong> Il n'y a pas assez de créneaux pour toutes les familles.
        Capacité totale : {{ $totalCapacity }} — Familles à planifier : {{ $familiesNeeded }}.
        Veuillez ajouter des plages horaires dans la gestion des saisons.
    </div>
    @endif

    {{-- Collapsed by default: the page is used to follow the list --}}
    <div class="page-header" x-data="{ open: false }">
        <h1 class="section-title">
            <button type="button" class="collapsible-toggle" x-on:click="open = !open" x-bind:aria-expanded="open.toString()" aria-controls="confirmation-actions">
                <svg class="collapsible-chevron" x-bind:class="open && 'collapsible-chevron--open'" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"/></svg>
                <span>Convocations</span>
            </button>
        </h1>
        <div id="confirmation-actions" class="collapsible-body" x-show="open" x-cloak>
            <div class="action-bar">
                @if($familyCount > 0)
                <button
                    wire:click="sendEmails"
                    wire:confirm="Envoyer l'e-mail de confirmation à {{ $familyCount }} famille(s) ?{{ $confirmationsSent ? ' Des e-mails ont déjà été envoyés : toutes ces familles le recevront à nouveau.' : '' }}"
                    wire:loading.attr="disabled"
                    class="btn-confirm btn-sm"
                >
                    <span wire:loading.remove wire:target="sendEmails">📤 Envoyer les e-mails</span>
                    <span wire:loading wire:target="sendEmails">Envoi en cours...</span>
                </button>
                <button wire:click="showEmailPreview" class="btn-blue btn-sm">👁️ Prévisualiser l'e-mail</button>
                @endif
                @unless($confirmationsSent)
                <button wire:click="recalculateSlots" wire:confirm="Êtes-vous sûr de vouloir recalculer tous les créneaux ? Les assignations existantes seront réinitialisées." class="btn-warning btn-sm">🔄 Recalculer les créneaux</button>
                @endunless
            </div>
            <p class="text-muted">📧 <strong>{{ $familyCount }} famille(s) avec cadeaux prêts</strong> (imprimés ou reçus) : l'e-mail de confirmation leur donne leur créneau de retrait.</p>
            @if($confirmationsSent)
            <p class="field-help">Des e-mails de confirmation ont déjà été envoyés : les créneaux ne peuvent plus être recalculés. Les nouvelles familles reçoivent un créneau libre à l'ouverture de la page.</p>
            @endif
        </div>
    </div>

    {{-- Email preview modal --}}
    @if($showPreview)
    <div class="modal-backdrop" wire:click.self="closePreview">
        <div class="modal-panel">
            <div class="modal-header">
                <h3 class="section-title">Prévisualisation de l'e-mail</h3>
                <button wire:click="closePreview" class="btn-icon">✕</button>
            </div>
            <div class="modal-body"> {!! $previewHtml !!}
            </div>
        </div>
    </div>
    @endif

    @if($families->isNotEmpty())
    {{-- The show / hide choice of the families that picked up their gifts is kept in the browser, per user --}}
    <div class="space-y-2" x-data="{ showGiven: $persist(true).as('confirmations-show-given-{{ auth()->id() }}') }">
        <div class="section-header">
            <div class="action-bar">
                <h2 class="section-title">Liste des familles</h2>
                <p class="field-help">Page actualisée automatiquement toutes les {{ \App\Livewire\Admin\SendConfirmations::REFRESH_SECONDS }} secondes.</p>
            </div>
            @if($givenFamiliesCount > 0)
            <label class="checkbox-option">
                <input type="checkbox" class="checkbox-input" x-model="showGiven">
                Afficher les familles ayant retiré leurs cadeaux ({{ $givenFamiliesCount }})
            </label>
            @endif
        </div>

        {{-- Desktop table --}}
        <div class="hidden md:block table-container">
            <table class="table-full table-compact">
                <thead class="table-head">
                    <tr>
                        <th class="table-header">N° famille</th>
                        <th class="table-header">Famille</th>
                        <th class="table-header">Enfants</th>
                        <th class="table-header">Retrait</th>
                        <th class="table-header">Date</th>
                        <th class="table-header">Créneau</th>
                        <th class="table-header">Dernier e-mail</th>
                    </tr>
                </thead>
                <tbody class="table-divider">
                    @foreach($families as $family)
                    <tr wire:key="family-row-{{ $family['family_id'] }}" @if($family['all_given']) class="row-done" x-show="showGiven" @endif>
                        <td class="table-cell font-mono font-bold">{{ $family['family_number'] ?? '-' }}</td>
                        <td class="table-cell">
                            <x-admin.family-name-button :familyId="$family['family_id']" :name="$family['family_name']" />
                            <div class="cell-subtext">{{ $family['family_email'] }}</div>
                        </td>
                        <td class="table-cell">{{ $family['children_count'] }}</td>
                        <td class="table-cell">
                            <x-admin.pickup-status :givenCount="$family['given_count']" :giftsCount="$family['children_count']" />
                        </td>
                        <td class="table-cell-muted">{{ $family['slot_date'] ?? '-' }}</td>
                        <td class="table-cell-muted">
                            @if($family['slot_start'] && $family['slot_end'])
                            {{ $family['slot_start'] }} - {{ $family['slot_end'] }}
                            @else
                            <span class="badge--warning">Non assigné</span>
                            @endif
                        </td>
                        <td class="table-cell-muted" data-local-datetime="{{ $family['last_email']?->toIso8601String() }}">{{ $family['last_email']?->format('d/m/Y H:i') ?? '-' }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        {{-- Mobile cards --}}
        <div class="md:hidden card-list">
            @foreach($families as $family)
            <div wire:key="family-card-{{ $family['family_id'] }}" @if($family['all_given']) class="card-compact row-done" x-show="showGiven" @else class="card-compact" @endif>
                <div class="section-header">
                    <span class="detail-value">
                        <span class="font-mono">{{ $family['family_number'] ?? '-' }}</span>
                        <x-admin.family-name-button :familyId="$family['family_id']" :name="$family['family_name']" />
                    </span>
                    <x-admin.pickup-status :givenCount="$family['given_count']" :giftsCount="$family['children_count']" />
                </div>
                <div class="mobile-detail-grid">
                    <div>
                        <span class="detail-value">Créneau :</span>
                        @if($family['slot_start'] && $family['slot_end'])
                        {{ $family['slot_date'] }} {{ $family['slot_start'] }} - {{ $family['slot_end'] }}
                        @else
                        <span class="badge--warning">Non assigné</span>
                        @endif
                    </div>
                    <div><span class="detail-value">Enfants :</span> {{ $family['children_count'] }}</div>
                    <div class="mobile-detail-full">
                        <span class="detail-value">Dernier e-mail :</span>
                        <span data-local-datetime="{{ $family['last_email']?->toIso8601String() }}">{{ $family['last_email']?->format('d/m/Y H:i') ?? '-' }}</span>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>
    @endif
    @endif
</div>
