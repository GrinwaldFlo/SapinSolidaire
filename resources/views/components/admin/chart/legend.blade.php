{{-- Legend of a chart: series = [['label' => ..., 'color' => 1-8], ...] --}}
@props(['series'])

<ul class="chart-legend">
    @foreach($series as $serie)
        <li class="chart-legend-item">
            <span class="chart-swatch chart-series-{{ $serie['color'] }}" aria-hidden="true"></span>
            {{ $serie['label'] }}
        </li>
    @endforeach
</ul>
