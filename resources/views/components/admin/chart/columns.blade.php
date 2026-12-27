{{-- Grouped columns: categories on the x axis, series = [['label', 'color', 'values' => one per category, null = no column, 'titles' => optional tooltips], ...].
    dense: many categories such as days (wide chart, scrolls on mobile). Slot filter: field above the chart. --}}
@props(['title', 'categories', 'series', 'dense' => false, 'filter' => null])

@php($chart = new \App\Support\ColumnChart($categories, $series, $dense))

<section class="stat-card chart-card">
    <h2 class="section-title">{{ $title }}</h2>
    @if($filter)
        <div class="chart-filter">{{ $filter }}</div>
    @endif
    @if(count($series) > 1)
        <x-admin.chart.legend :series="$series" />
    @endif

    <div class="chart-scroll">
    <svg class="chart-svg {{ $dense ? 'chart-svg--dense' : '' }}" viewBox="0 0 {{ $chart->width }} {{ $chart::HEIGHT }}" role="img" aria-label="{{ $title }}">
        @foreach($chart->ticks as $tick)
            <line class="{{ $loop->first ? 'chart-axis' : 'chart-grid' }}" x1="{{ $chart::LEFT }}" x2="{{ $chart->width }}" y1="{{ $tick['y'] }}" y2="{{ $tick['y'] }}" />
            <text class="chart-text" x="{{ $chart::LEFT - 8 }}" y="{{ $tick['y'] + 4 }}" text-anchor="end">{{ $tick['label'] }}</text>
        @endforeach

        @foreach($chart->columns as $column)
            <g class="chart-column">
                <title>{{ $column['title'] }}</title>
                <path class="chart-mark chart-series-{{ $column['color'] }}" d="{{ $column['path'] }}" />
                <text class="chart-value" x="{{ $column['x'] }}" y="{{ $column['y'] - 5 }}" text-anchor="middle">{{ $column['value'] }}</text>
            </g>
        @endforeach

        @foreach($chart->labels as $label)
            <text class="chart-text" x="{{ $label['x'] }}" y="{{ $chart::BASELINE + 20 }}" text-anchor="middle"><title>{{ $label['name'] }}</title>{{ $label['label'] }}</text>
        @endforeach
    </svg>
    </div>

    @if($slot->isNotEmpty())
        <p class="field-help">{{ $slot }}</p>
    @endif
</section>
