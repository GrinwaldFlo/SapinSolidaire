@props(['title', 'icon'])

{{-- Small icon-only button (icon: pen, refresh, undo); wire:click / wire:confirm are passed as attributes. --}}
<button
    type="button"
    {{ $attributes->merge(['class' => 'btn-icon']) }}
    title="{{ $title }}"
    aria-label="{{ $title }}"
>
    <svg class="btn-icon-svg" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
        @switch($icon)
            @case('pen')
                <path d="M15.232 5.232l3.536 3.536M9 13l6.232-6.232a2.5 2.5 0 113.536 3.536L12.536 16.536 8 18l1.464-4.536z"/>
                @break
            @case('refresh')
                <path d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                @break
            @case('undo')
                <path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/>
                <path d="M3 3v5h5"/>
                @break
        @endswitch
    </svg>
</button>
