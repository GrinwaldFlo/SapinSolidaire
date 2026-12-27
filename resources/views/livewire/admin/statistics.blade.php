@php
    use App\Services\Statistics\SeasonStatistics;

    $names = array_column($seasons, 'name');
    $series = fn (string $label, int $color, string $key): array => ['label' => $label, 'color' => $color, 'values' => array_column($seasons, $key)];
@endphp

<div class="page-stack">
    <h1 class="section-title">Statistiques</h1>

    @if($seasons === [])
        <div class="notice-warning">Aucune demande depuis {{ SeasonStatistics::FIRST_YEAR }}.</div>
    @else
        <div class="table-container">
            <table class="table-full table-compact">
                <thead class="table-head">
                    <tr>
                        <th class="table-header">Saison</th>
                        <th class="table-header-center">Familles</th>
                        <th class="table-header-center">Enfants</th>
                        <th class="table-header-center">Enfants par famille</th>
                        <th class="table-header-center">Nouvelles familles</th>
                        <th class="table-header-center">Familles déjà venues</th>
                        <th class="table-header-center">Cadeaux refusés</th>
                        <th class="table-header-center">Cadeaux donnés</th>
                    </tr>
                </thead>
                <tbody class="table-divider">
                    @foreach($seasons as $season)
                        <tr wire:key="season-{{ $season['id'] }}">
                            <td class="table-cell">{{ $season['name'] }}{{ $season['active'] ? ' (en cours)' : '' }}</td>
                            <td class="table-cell-center">{{ $season['families'] }}</td>
                            <td class="table-cell-center">{{ $season['children'] }}</td>
                            <td class="table-cell-center">{{ number_format($season['childrenPerFamily'], 1, ',') }}</td>
                            <td class="table-cell-center">{{ $season['newFamilies'] ?? '—' }}</td>
                            <td class="table-cell-center">{{ $season['returningFamilies'] ?? '—' }}</td>
                            <td class="table-cell-center">{{ $season['refused'] }}</td>
                            <td class="table-cell-center">{{ $season['given'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-admin.chart.columns :title="'Inscriptions par date — '.$registrationSeason['name']" :categories="$registrations['days']" dense
            :series="[['label' => 'Inscriptions', 'color' => $registrationSeason['color'], 'values' => $registrations['values'], 'titles' => $registrations['titles']]]">
            @if(count($seasons) > 1)
                <x-slot:filter>
                    <label for="registration-season" class="field-label">Saison</label>
                    <select id="registration-season" wire:model.live="registrationSeasonId" class="field-input">
                        @foreach(array_reverse($seasons) as $season)
                            <option value="{{ $season['id'] }}">{{ $season['name'] }}</option>
                        @endforeach
                    </select>
                </x-slot:filter>
            @endif

            Nombre de familles ayant envoyé leur demande chaque jour, à la date du premier envoi : les modifications ne sont pas comptées. Survoler une colonne affiche la date et le total atteint.
        </x-admin.chart.columns>

        <div class="chart-grid-layout">
            @if(count($seasons) > 1)
                <x-admin.chart.columns title="Nouvelles familles et familles déjà venues" :categories="$names"
                    :series="[$series('Nouvelles', 1, 'newFamilies'), $series('Déjà venues', 2, 'returningFamilies')]">
                    Une famille « déjà venue » a fait une demande lors d'une saison précédente, depuis {{ SeasonStatistics::FIRST_YEAR }}. La première saison n'a pas de comparaison possible.
                </x-admin.chart.columns>
            @endif

            <x-admin.chart.columns title="Cadeaux refusés et donnés" :categories="$names"
                :series="[$series('Refusés', 1, 'refused'), $series('Donnés', 2, 'given')]">
                Refusés : refus définitifs et corrections que la famille n'a pas faites.
            </x-admin.chart.columns>

            <x-admin.chart.histogram title="Âge des enfants" :seasons="$seasons" :data="$ages">
                Âge au 31 décembre de l'année de la saison. L'âge maximum fixé dans les paramètres influence ces chiffres.
            </x-admin.chart.histogram>

            <x-admin.chart.histogram title="Familles par commune" :seasons="$seasons" :data="$towns" others-label="Autres communes">
                Selon l'adresse actuelle de la famille.
            </x-admin.chart.histogram>
        </div>

        <x-admin.chart.histogram title="Cadeaux les plus demandés" :seasons="$seasons" :data="$gifts" others-label="Autres cadeaux">
            Les cadeaux aux noms semblables sont regroupés automatiquement : cliquer sur un nom affiche les textes regroupés. Une demande citant plusieurs cadeaux est comptée une fois, pour le premier.
        </x-admin.chart.histogram>
    @endif
</div>
