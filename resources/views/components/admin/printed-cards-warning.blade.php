@props(['request' => null, 'children' => null, 'familyNumber' => null])

{{-- Warning shown before a final rejection when children already have a printed gift card.
     Give the request, or the printed children (models or arrays: first_name, code, status_label) and the family number. --}}
@php
    $printedChildren = collect($children ?? $request?->childrenWithPrintedCard() ?? []);
    $familyNumber ??= $request?->family_number;
@endphp

@if($printedChildren->isNotEmpty())
    <div {{ $attributes->merge(['class' => 'notice-warning']) }}>
        <p class="notice-title">Attention : des cartes cadeau sont déjà imprimées</p>
        <p class="notice-text">Le refus définitif refusera aussi ces enfants : leurs étiquettes doivent être détruites et leurs cadeaux retirés. Leurs codes et le numéro de famille {{ $familyNumber }} seront libérés et réutilisés au prochain tirage.</p>
        <ul class="notice-list">
            @foreach($printedChildren as $child)
                <li>{{ data_get($child, 'first_name') }} — {{ data_get($child, 'code') ?? 'sans code' }} ({{ data_get($child, 'status_label') }})</li>
            @endforeach
        </ul>
    </div>
@endif
