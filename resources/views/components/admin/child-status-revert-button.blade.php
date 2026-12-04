@props(['child'])

@php($previousLabel = \App\Models\Child::statusLabels()[$child->previousDistributionStatus()])

<x-admin.icon-button
    icon="undo"
    wire:click="revertDistributionStatus('{{ $child->id }}')"
    wire:confirm="Remettre cet enfant au statut « {{ $previousLabel }} » ?"
    title="Remettre au statut « {{ $previousLabel }} »"
/>
