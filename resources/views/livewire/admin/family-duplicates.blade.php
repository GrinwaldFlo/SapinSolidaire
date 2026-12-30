<div class="space-y-6">
    <h1 class="section-title">Détection de doublons</h1>

    @if(session('success'))
        <div class="notice-success">{{ session('success') }}</div>
    @endif

    {{-- Controls --}}
    <div class="card-sm flex flex-wrap items-end gap-4">
        <div class="flex-1 min-w-48">
            <label class="field-label">Seuil de similarité minimum : {{ $threshold }}%</label>
            <input type="range" min="10" max="90" step="5" wire:model.live="threshold" class="w-full accent-green-600">
        </div>
        <button wire:click="scan" wire:loading.attr="disabled" wire:loading.class="opacity-50 cursor-not-allowed" class="btn-blue flex items-center gap-2">
            <svg wire:loading wire:target="scan" class="animate-spin h-4 w-4" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
            </svg>
            <span wire:loading.remove wire:target="scan">Analyser les familles</span>
            <span wire:loading wire:target="scan">Analyse en cours…</span>
        </button>
    </div>

    {{-- Results --}}
    <div wire:loading wire:target="scan" class="notice-info flex items-center gap-3">
        <svg class="animate-spin h-5 w-5 shrink-0" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>
        </svg>
        <span>Analyse en cours, veuillez patienter…</span>
    </div>

    @if($pairs === null)
        <div wire:loading.remove wire:target="scan" class="notice-info">Cliquez sur « Analyser les familles » pour détecter les potentiels doublons.</div>
    @elseif($pairs->isEmpty())
        <div class="notice-success">Aucun doublon détecté avec un seuil de {{ $threshold }}%.</div>
    @else
        <p class="text-muted text-sm">{{ $pairs->count() }} paire(s) suspecte(s) trouvée(s), triée(s) par similarité décroissante.</p>

        <div class="space-y-4">
            @foreach($pairs as $pair)
                @php
                    $aId = $pair['familyA']['id'];
                    $bId = $pair['familyB']['id'];
                    $score = $pair['score'];
                    $details = $pair['details'];
                    $colorClass = $score >= 75 ? 'badge--rejected' : ($score >= 55 ? 'badge--warning' : 'badge--neutral');
                @endphp
                <div class="card space-y-4" wire:key="pair-{{ $aId }}-{{ $bId }}">
                    {{-- Header --}}
                    <div class="flex items-center justify-between gap-4 flex-wrap">
                        <div class="flex items-center gap-3 flex-wrap">
                            <span class="{{ $colorClass }} text-sm font-bold">{{ $score }}%</span>
                            <span class="text-muted text-sm">
                                Nom: {{ $details['last_name'] }}pts &bull;
                                Prénom: {{ $details['first_name'] }}pts &bull;
                                Adresse: {{ round($details['street_name'] + $details['postal_code'] + $details['city'], 1) }}pts &bull;
                                Tél: {{ $details['phone'] }}pts &bull;
                                Enfants: {{ $details['children'] }}pts
                            </span>
                        </div>
                        <div class="flex gap-2 flex-wrap">
                            <button wire:click="openMerge('{{ $aId }}', '{{ $bId }}')" class="btn-confirm">
                                Fusionner…
                            </button>
                            <button wire:click="dismissPair('{{ $aId }}', '{{ $bId }}')" class="btn-secondary" title="Ne plus proposer cette paire lors des prochaines analyses">
                                Ignorer
                            </button>
                        </div>
                    </div>

                    {{-- Side-by-side comparison --}}
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        @foreach(['A', 'B'] as $side)
                            @php $f = $side === 'A' ? $pair['familyA'] : $pair['familyB']; @endphp
                            <div class="card-sm space-y-2">
                                <p class="sub-label">Famille {{ $side }}</p>
                                <p class="detail-value font-semibold">{{ $f['first_name'] }} {{ $f['last_name'] }}</p>
                                <p class="text-muted text-sm break-all">{{ $f['email'] }}</p>
                                @if($f['phone'])
                                    <p class="text-muted text-sm">{{ $f['phone'] }}</p>
                                @endif
                                <p class="text-muted text-sm">
                                    {{ implode(', ', array_filter([$f['street_name'], $f['house_no'], $f['postal_code'], $f['city']])) }}
                                </p>
                                @if(!empty($f['seasons']))
                                    <div class="mt-1 flex flex-wrap gap-1">
                                        @foreach($f['seasons'] as $season)
                                            <span class="badge--info text-xs">{{ $season }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    {{-- Ignored pairs (undo "Ignorer") --}}
    <div class="table-container">
        <div class="card-sm section-header">
            <h2 class="section-title">Paires ignorées ({{ $dismissedCount }})</h2>
            @if($dismissedCount > 0)
                <button wire:click="$toggle('showDismissed')" class="btn-secondary btn-sm">
                    {{ $showDismissed ? 'Masquer' : 'Afficher' }}
                </button>
            @endif
        </div>

        @if($showDismissed && $dismissals->isNotEmpty())
            <table class="table-full">
                <thead class="table-head">
                    <tr>
                        <th class="table-header">Famille A</th>
                        <th class="table-header">Famille B</th>
                        <th class="table-header">Ignorée le</th>
                        <th class="table-header"></th>
                    </tr>
                </thead>
                <tbody class="table-divider">
                    @foreach($dismissals as $dismissal)
                        <tr wire:key="dismissal-{{ $dismissal->id }}">
                            @foreach([$dismissal->familyA, $dismissal->familyB] as $f)
                                <td class="table-cell">
                                    {{ $f->first_name }} {{ $f->last_name }}
                                    <div class="cell-subtext">{{ $f->email }}</div>
                                </td>
                            @endforeach
                            <td class="table-cell-muted">
                                {{ \App\Support\LocalTime::format($dismissal->created_at) }}
                                @if($dismissal->user)
                                    <div class="cell-subtext">par {{ $dismissal->user->name }}</div>
                                @endif
                            </td>
                            <td class="table-cell">
                                <button wire:click="restorePair('{{ $dismissal->id }}')" class="btn-secondary btn-sm" title="Proposer de nouveau cette paire comme doublon potentiel">
                                    Restaurer
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
    </div>

    {{-- Merge Modal --}}
    @if($showMergeModal && $modalPair)
        <div class="modal-backdrop" wire:click.self="closeMerge">
            <div class="modal-panel max-w-3xl">
                <div class="modal-header">
                    <h2 class="font-semibold text-lg">Fusionner deux familles</h2>
                    <button wire:click="closeMerge" class="text-muted hover:text-red-500 text-2xl leading-none">&times;</button>
                </div>

                <div class="p-6 space-y-6">
                    {{-- Keep side selection --}}
                    <div>
                        <p class="field-label mb-2">Quelle famille souhaitez-vous conserver ?</p>
                        <div class="grid grid-cols-2 gap-3">
                            @foreach(['A', 'B'] as $side)
                                @php $f = $side === 'A' ? $modalPair['familyA'] : $modalPair['familyB']; @endphp
                                <button
                                    wire:click="$set('keepSide', '{{ $side }}')"
                                    class="{{ $keepSide === $side ? 'ring-2 ring-green-500' : '' }} card-sm text-left space-y-1 w-full transition"
                                >
                                    <p class="sub-label">Famille {{ $side }}</p>
                                    <p class="detail-value font-semibold">{{ $f['first_name'] }} {{ $f['last_name'] }}</p>
                                    <p class="text-muted text-sm break-all">{{ $f['email'] }}</p>
                                    @if($f['phone'])<p class="text-muted text-sm">{{ $f['phone'] }}</p>@endif
                                    <div class="badge-row">
                                        @if($f['excluded'] ?? false)
                                            <span class="badge--rejected" title="{{ $f['exclusion_reason'] }}">Exclue{{ $f['excluded_at'] ? ' depuis le '.$f['excluded_at'] : '' }}</span>
                                        @else
                                            <span class="badge--neutral">Non exclue</span>
                                        @endif
                                    </div>
                                    @if($f['excluded'] ?? false)
                                        <p class="cell-subtext">Motif : {{ $f['exclusion_reason'] ?: '—' }}</p>
                                    @endif
                                    @foreach($f['requests'] as $req)
                                        <div class="badge-row">
                                            <span class="badge--info">{{ $req['season'] }}</span>
                                            @isset($req['status_label'])
                                                <span class="{{ $req['status_badge_class'] }}">{{ $req['status_label'] }}</span>
                                            @endisset
                                        </div>
                                    @endforeach
                                </button>
                            @endforeach
                        </div>
                    </div>

                    {{-- Field-level overrides --}}
                    @php
                        $familyFields = [
                            'email'       => 'Email',
                            'first_name'  => 'Prénom',
                            'last_name'   => 'Nom',
                            'phone'       => 'Téléphone',
                            'street_name' => 'Rue',
                            'house_no'    => 'N° de rue',
                            'postal_code' => 'Code postal',
                            'city'        => 'Ville',
                        ];
                        $keptFamily    = $keepSide === 'A' ? $modalPair['familyA'] : $modalPair['familyB'];
                        $removedFamily = $keepSide === 'A' ? $modalPair['familyB'] : $modalPair['familyA'];
                    @endphp

                    <div>
                        <p class="field-label mb-2">Champs à conserver (cochez pour utiliser la valeur de l'autre famille)</p>
                        <div class="divide-y divide-gray-200 dark:divide-zinc-700">
                            @foreach($familyFields as $field => $label)
                                @php
                                    $valA = $keptFamily[$field] ?? '';
                                    $valB = $removedFamily[$field] ?? '';
                                    $differ = $valA !== $valB;
                                @endphp
                                @if($differ)
                                    <div class="py-2 flex items-center gap-3 flex-wrap">
                                        <span class="w-28 shrink-0 detail-label text-xs">{{ $label }}</span>
                                        <div class="flex-1 grid grid-cols-2 gap-2 text-sm">
                                            <div class="{{ !in_array($field, $overrideFields) ? 'font-semibold detail-value' : 'text-muted line-through' }} break-all">
                                                {{ $valA ?: '—' }}
                                                @if(!in_array($field, $overrideFields))
                                                    <span class="badge--validated ml-1 text-xs">Conservé</span>
                                                @endif
                                            </div>
                                            <div class="{{ in_array($field, $overrideFields) ? 'font-semibold detail-value' : 'text-muted line-through' }} break-all">
                                                {{ $valB ?: '—' }}
                                                @if(in_array($field, $overrideFields))
                                                    <span class="badge--validated ml-1 text-xs">Conservé</span>
                                                @endif
                                            </div>
                                        </div>
                                        <label class="flex items-center gap-1 text-sm cursor-pointer shrink-0">
                                            <input type="checkbox"
                                                wire:model.live="overrideFields"
                                                value="{{ $field }}"
                                                class="accent-green-600">
                                            Utiliser l'autre
                                        </label>
                                    </div>
                                @else
                                    <div class="py-2 flex items-center gap-3 text-sm text-muted">
                                        <span class="w-28 shrink-0 detail-label text-xs">{{ $label }}</span>
                                        <span class="break-all">{{ $valA ?: '—' }}</span>
                                        <span class="badge--neutral text-xs ml-auto">Identique</span>
                                    </div>
                                @endif
                            @endforeach

                            {{-- Exclusion: kept family state unless the other one is chosen --}}
                            @php
                                $exclusionField = \App\Services\FamilyDuplicateService::EXCLUSION_FIELD;
                                $exclusionLabel = fn (array $family) => ($family['excluded'] ?? false)
                                    ? 'Exclue'.(($family['exclusion_reason'] ?? null) ? ' — '.$family['exclusion_reason'] : '')
                                    : 'Non exclue';
                                $useOtherExclusion = in_array($exclusionField, $overrideFields);
                            @endphp
                            @if($exclusionLabel($keptFamily) !== $exclusionLabel($removedFamily))
                                <div class="py-2 flex items-center gap-3 flex-wrap">
                                    <span class="w-28 shrink-0 detail-label text-xs">Exclusion</span>
                                    <div class="flex-1 grid grid-cols-2 gap-2 text-sm">
                                        <div class="{{ ! $useOtherExclusion ? 'font-semibold detail-value' : 'text-muted line-through' }} break-all">
                                            {{ $exclusionLabel($keptFamily) }}
                                            @if(! $useOtherExclusion)
                                                <span class="badge--validated ml-1 text-xs">Conservé</span>
                                            @endif
                                        </div>
                                        <div class="{{ $useOtherExclusion ? 'font-semibold detail-value' : 'text-muted line-through' }} break-all">
                                            {{ $exclusionLabel($removedFamily) }}
                                            @if($useOtherExclusion)
                                                <span class="badge--validated ml-1 text-xs">Conservé</span>
                                            @endif
                                        </div>
                                    </div>
                                    <label class="flex items-center gap-1 text-sm cursor-pointer shrink-0">
                                        <input type="checkbox"
                                            wire:model.live="overrideFields"
                                            value="{{ $exclusionField }}"
                                            class="accent-green-600">
                                        Utiliser l'autre
                                    </label>
                                </div>
                            @endif
                        </div>
                    </div>

                    {{-- Children preview --}}
                    @php
                        $allRequests = array_merge(
                            array_map(fn($r) => array_merge($r, ['side' => 'A']), $keptFamily['requests']),
                            array_map(fn($r) => array_merge($r, ['side' => 'B']), $removedFamily['requests']),
                        );
                        $genderLabels = ['boy' => 'Garçon', 'girl' => 'Fille', 'unspecified' => 'Non précisé'];
                    @endphp
                    @if(!empty($allRequests))
                        <div>
                            <p class="field-label mb-2">Aperçu des enfants après fusion</p>
                            <div class="space-y-2">
                                @foreach($allRequests as $req)
                                    <div class="card-sm text-sm space-y-1">
                                        <p class="detail-label">{{ $req['season'] }}
                                            <span class="badge--info ml-1 text-xs">Famille {{ $req['side'] }}</span>
                                            @isset($req['status_label'])
                                                <span class="{{ $req['status_badge_class'] }} ml-1 text-xs">{{ $req['status_label'] }}</span>
                                            @endisset
                                        </p>
                                        @if(!empty($req['children']))
                                                            <ul class="list-disc list-inside text-muted">
                                                                @foreach(collect($req['children'])->sortBy('birth_year') as $child)
                                                    <li>{{ $child['first_name'] }} ({{ $child['birth_year'] ?? '?' }}) — {{ $genderLabels[$child['gender']] ?? 'Non précisé' }}</li>
                                                @endforeach
                                            </ul>
                                        @else
                                            <p class="text-muted">Aucun enfant</p>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    {{-- Effect of the exclusion choice on the active-season request --}}
                    @if($mergeOutcome['rejects_request'])
                        <div class="notice-error">
                            <p class="notice-title">La famille fusionnée sera exclue</p>
                            <p class="notice-text">Sa demande de la saison active sera refusée définitivement, avec tous ses enfants (motif : {{ $mergeOutcome['exclusion_reason'] ?: \App\Services\FamilyDuplicateService::DEFAULT_EXCLUSION_REASON }}). Pour garder la famille, cochez « Utiliser l'autre » sur la ligne Exclusion ou conservez l'autre famille.</p>
                        </div>
                        <x-admin.printed-cards-warning :children="$mergeOutcome['printed_children']" :family-number="$mergeOutcome['family_number']" />
                    @elseif($mergeOutcome['reopens_request'])
                        <div class="notice-info">
                            <p class="notice-title">L'exclusion de la famille sera levée</p>
                            <p class="notice-text">Sa demande de la saison active, refusée définitivement, sera remise en attente de validation de la famille.</p>
                        </div>
                    @endif

                    <div class="notice-warning text-sm">
                        ⚠️ Cette action est irréversible. La famille supprimée et toutes ses données seront définitivement effacées. Les demandes et enfants seront transférés vers la famille conservée.
                    </div>
                </div>

                <div class="modal-footer modal-actions">
                    <button wire:click="closeMerge" class="btn-secondary">Annuler</button>
                    <button wire:click="dismissCurrentPair" class="btn-secondary" title="Ne plus proposer cette paire lors des prochaines analyses">Ignorer</button>
                    <button wire:click="confirmMerge" wire:loading.attr="disabled" wire:target="confirmMerge" class="btn-danger">
                        <span wire:loading.remove wire:target="confirmMerge">Fusionner définitivement</span>
                        <span wire:loading wire:target="confirmMerge">Fusion en cours…</span>
                    </button>
                </div>
            </div>
        </div>
    @endif
</div>
