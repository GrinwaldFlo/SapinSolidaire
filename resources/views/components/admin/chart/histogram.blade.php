{{--
    Horizontal bars: one row per category, one bar per season.
    data = ['rows' => [['label', 'values' => one per season, 'details' => optional text], ...], 'others' => values|null]
--}}
@props(['title', 'seasons', 'data', 'othersLabel' => 'Autres'])

@php
    $series = array_map(fn (array $season): array => ['label' => $season['name'], 'color' => $season['color']], $seasons);
    $highest = max([1, ...array_merge(...array_column($data['rows'], 'values'))]);
@endphp

<section class="stat-card chart-card">
    <h2 class="section-title">{{ $title }}</h2>
    @if(count($series) > 1)
        <x-admin.chart.legend :series="$series" />
    @endif

    <dl class="chart-rows">
        @foreach($data['rows'] as $row)
            <div class="chart-row">
                <dt class="chart-row-label">
                    @if(filled($row['details'] ?? null))
                        <details>
                            <summary class="chart-row-summary">{{ $row['label'] }}</summary>
                            <span class="field-help">{{ $row['details'] }}</span>
                        </details>
                    @else
                        {{ $row['label'] }}
                    @endif
                </dt>
                <dd class="chart-row-bars">
                    @foreach($series as $index => $serie)
                        <div class="chart-bar-line" title="{{ $serie['label'] }} : {{ $row['values'][$index] }}">
                            <span class="chart-bar-value">{{ $row['values'][$index] }}</span>
                            <progress class="chart-bar chart-series-{{ $serie['color'] }}" value="{{ $row['values'][$index] }}" max="{{ $highest }}" aria-label="{{ $row['label'] }}, {{ $serie['label'] }}"></progress>
                        </div>
                    @endforeach
                </dd>
            </div>
        @endforeach
    </dl>

    @if($data['others'])
        <p class="field-help">
            {{ $othersLabel }} :
            @foreach($series as $index => $serie){{ $loop->first ? '' : ', ' }}{{ $data['others'][$index] }} ({{ $serie['label'] }})@endforeach.
        </p>
    @endif

    @if($slot->isNotEmpty())
        <p class="field-help">{{ $slot }}</p>
    @endif
</section>
