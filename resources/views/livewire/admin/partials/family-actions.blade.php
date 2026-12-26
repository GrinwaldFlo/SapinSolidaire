@php
    $actionRequest = $activeSeason ? $family->giftRequests->firstWhere('season_id', $activeSeason->id) : null;
    $isFinalRequest = $actionRequest?->status === \App\Models\GiftRequest::STATUS_REJECTED_FINAL;
    $isExcluded = $family->isExcluded();
    $excludeConfirm = $actionRequest && ! $isFinalRequest && $actionRequest->childrenWithPrintedCard()->isNotEmpty()
        ? 'Exclure définitivement cette famille ? Ses cartes cadeau déjà imprimées seront annulées et ses numéros réutilisés.'
        : 'Exclure définitivement cette famille ?';
    $deleteConfirm = "Supprimer définitivement la famille {$family->full_name} ? Ses demandes de toutes les saisons, ses enfants, ses liens d'accès et ses justificatifs seront effacés. Cette action est irréversible.";
@endphp
@php
    $reasonKey = \App\Livewire\Admin\FamilyManagement::exclusionReasonKey($family->id);
@endphp
<div x-data="{ action: '' }" class="family-actions">
    <div class="badge-row">
        @if($isExcluded)
            <span class="badge--rejected" title="{{ $family->exclusion_reason }}">{{ \App\Models\GiftRequest::statusLabels()[\App\Models\GiftRequest::STATUS_REJECTED_FINAL] }}</span>
        @elseif($actionRequest)
            <span class="{{ $actionRequest->status_badge_class }}">{{ $actionRequest->status_label }}</span>
        @else
            <span class="badge--neutral">Aucune demande cette saison</span>
        @endif
    </div>
    <select x-model="action" class="field-input">
        <option value="">Choisir une action</option>
        @if($actionRequest)
            <option value="reset_pending">Remettre en attente</option>
        @elseif($isExcluded)
            <option value="reset_pending">Lever l'exclusion</option>
        @endif
        @if(! $isExcluded || ($actionRequest && ! $isFinalRequest))
            <option value="exclude">Exclure la famille</option>
        @endif
        @if($canDelete)
            <option value="delete">Supprimer définitivement la famille</option>
        @endif
    </select>
    @if(!empty($predefinedRejectionMessages))
        <select
            x-show="action === 'exclude'"
            x-on:change="if ($event.target.value !== '') { $wire.insertExclusionTemplate('{{ $family->id }}', $event.target.value); } $event.target.value = '';"
            class="field-input"
        >
            <option value="">Insérer un message prédéfini</option>
            @foreach($predefinedRejectionMessages as $index => $template)
                <option value="{{ $index }}">{{ \Illuminate\Support\Str::limit($template, 60) }}</option>
            @endforeach
        </select>
    @endif
    <textarea
        x-show="action === 'exclude'"
        wire:model="{{ $reasonKey }}"
        class="field-input"
        rows="2"
        placeholder="Motif de l'exclusion (obligatoire)"
    ></textarea>
    @if($actionRequest && ! $isFinalRequest)
        <div x-show="action === 'exclude'">
            <x-admin.printed-cards-warning :request="$actionRequest" />
        </div>
    @endif
    @if($canDelete && $actionRequest)
        <div x-show="action === 'delete'">
            <x-admin.printed-cards-warning :request="$actionRequest" effect="La suppression effacera aussi ces enfants" />
        </div>
    @endif
    @error($reasonKey)
        <p class="field-error">{{ $message }}</p>
    @enderror
    <button
        type="button"
        x-on:click="
            if (action === 'exclude' && !confirm(@js($excludeConfirm))) { return; }
            @if($canDelete) if (action === 'delete' && !confirm(@js($deleteConfirm))) { return; } @endif
            $wire.applyAction('{{ $family->id }}', action).then((applied) => { if (applied) { action = ''; } });
        "
        class="btn-gray btn-sm"
        x-bind:disabled="!action"
    >
        Appliquer
    </button>
</div>
