<div class="page-stack">
    <h1 class="section-title">Relances</h1>

    @if(session()->has('message'))
        <div class="notice-success">{{ session('message') }}</div>
    @endif
    @if(session()->has('error'))
        <div class="notice-error">{{ session('error') }}</div>
    @endif

    <nav class="tab-bar" aria-label="Types de relances">
        @foreach($tabs as $tabKey => $tabLabel)
            <button type="button" wire:click="$set('tab', '{{ $tabKey }}')" wire:key="tab-{{ $tabKey }}"
                @class(['tab-item', 'tab-item--active' => $currentTab === $tabKey])
                @if($currentTab === $tabKey) aria-current="page" @endif>
                {{ $tabLabel }}
            </button>
        @endforeach
    </nav>

    @if($currentTab === \App\Livewire\Admin\Reminders::LIST_FAMILIES)
        @include('livewire.admin.partials.family-season-list')
    @elseif(! $activeSeason)
        <div class="notice-warning">Aucune saison n'est actuellement active.</div>
    @elseif($currentTab === \App\Livewire\Admin\Reminders::LIST_ACCESS_LINKS)
        @include('livewire.admin.partials.access-link-reminders')
    @elseif($currentTab === \App\Livewire\Admin\Reminders::LIST_NEW_SEASON)
        @include('livewire.admin.partials.new-season-invitations')
    @else
        @include('livewire.admin.partials.correction-reminders')
    @endif
</div>
