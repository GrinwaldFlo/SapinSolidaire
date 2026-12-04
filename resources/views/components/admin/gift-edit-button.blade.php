@props(['childId'])

<x-admin.icon-button icon="pen" wire:click="editGift('{{ $childId }}')" title="Modifier le cadeau" />
