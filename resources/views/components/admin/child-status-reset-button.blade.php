@props(['childId'])

<x-admin.icon-button
    icon="refresh"
    wire:click="resetRejectedChild('{{ $childId }}')"
    wire:confirm="Remettre cet enfant au statut « À valider » ?"
    title="Remettre à valider"
/>
