@props(['request' => null])

{{-- Warning shown before a final rejection when children already have a printed gift card --}}
@php
    $printedChildren = $request?->childrenWithPrintedCard() ?? collect();
@endphp

@if($printedChildren->isNotEmpty())
    <div {{ $attributes->merge(['class' => 'notice-warning']) }}>
        <p class="notice-title">Attention : des cartes cadeau sont déjà imprimées</p>
        <p class="notice-text">Le refus définitif refusera aussi ces enfants : leurs étiquettes doivent être détruites et leurs cadeaux retirés. Leurs codes et le numéro de famille {{ $request->family_number }} seront libérés et réutilisés au prochain tirage.</p>
        <ul class="notice-list">
            @foreach($printedChildren as $child)
                <li>{{ $child->first_name }} — {{ $child->code ?? 'sans code' }} ({{ $child->status_label }})</li>
            @endforeach
        </ul>
    </div>
@endif
