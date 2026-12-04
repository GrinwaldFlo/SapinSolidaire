{{-- Families tab of the Reminders page ($families: paginated families with a request in every checked season) --}}
<div class="notice-info">
    <p class="notice-text">Liste de toutes les familles. Cochez une ou plusieurs saisons pour n'afficher que les familles ayant fait une demande (quel que soit son statut) pour chacune des saisons cochées.</p>
</div>

<fieldset class="checkbox-group">
    <legend class="field-label">Saisons</legend>
    @forelse($this->seasons as $season)
        <label class="checkbox-option" wire:key="family-season-{{ $season->id }}">
            <input type="checkbox" class="checkbox-input" value="{{ $season->id }}" wire:model.live="familySeasonIds">
            {{ $season->name }}
        </label>
    @empty
        <span class="text-muted">Aucune saison</span>
    @endforelse
</fieldset>

<section class="page-stack">
    <div class="table-container">
        <table class="table-full">
            <thead class="table-head">
                <tr>
                    <th class="table-header">Nom</th>
                    <th class="table-header">Prénom</th>
                    <th class="table-header">E-mail</th>
                </tr>
            </thead>
            <tbody class="table-divider">
                @forelse($families as $family)
                    <tr wire:key="reminder-family-{{ $family->id }}">
                        <td class="table-cell">{{ $family->last_name }}</td>
                        <td class="table-cell">{{ $family->first_name }}</td>
                        <td class="table-cell">
                            <x-admin.contact.email :email="$family->email" />
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="table-empty">Aucune famille</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $families->links() }}
</section>
