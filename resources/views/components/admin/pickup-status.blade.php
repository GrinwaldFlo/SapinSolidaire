@props(['givenCount', 'giftsCount'])

{{-- Pickup progress of a family: gifts handed over among its printed cards --}}
@if($givenCount >= $giftsCount)
    <span class="badge--given">Retiré</span>
@elseif($givenCount > 0)
    <span class="badge--warning">Partiel {{ $givenCount }}/{{ $giftsCount }}</span>
@else
    <span class="badge--neutral">À retirer</span>
@endif
