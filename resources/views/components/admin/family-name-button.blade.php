@props(['familyId', 'name'])

{{-- Family name opening the family details dialog (ShowsFamilyModal + x-admin.family-modal) --}}
<button type="button" wire:click="showFamilyDetails('{{ $familyId }}')" class="link font-medium">{{ $name }}</button>
