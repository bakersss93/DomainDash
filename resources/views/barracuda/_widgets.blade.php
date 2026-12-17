{{-- Report widgets. Needs $widgets (list of {name,data}). Shape-aware: one number -> tile, label+number -> ranked bars, date+number -> daily bars, otherwise a table. --}}
@forelse ($widgets as $w)
    @php $c = \App\Services\Barracuda\BarracudaWidgets::classify($w); $t = \App\Services\Barracuda\BarracudaWidgets::table($w); @endphp
    <div class="dd-widget" style="margin-bottom:1.25rem;">
        <h3 class="dd-widget__title">{{ $w['name'] }}</h3>
        @if ($t['rows'] === [])
            <p class="ui-muted" style="font-size:var(--dd-text-sm);margin:0;">No data for this period.</p>
        @else
            @if ($c['kind'] === 'kpi')
                <div class="dd-widget__kpi"><span class="dd-widget__num">{{ number_format($c['value'], fmod($c['value'], 1) === 0.0 ? 0 : 1) }}</span>@if ($c['label'])<span class="ui-muted">{{ $c['label'] }}</span>@endif</div>
            @elseif ($c['kind'] === 'ranked')
                <ul class="dd-rank">
                    @foreach ($c['items'] as $i)
                        <li><span class="dd-rank__label" title="{{ $i['label'] }}">{{ $i['label'] }}</span><span class="dd-rank__track"><span class="dd-rank__fill" style="width:{{ $i['pct'] }}%"></span></span><span class="dd-rank__value">{{ number_format($i['value'], fmod($i['value'], 1) === 0.0 ? 0 : 1) }}</span></li>
                    @endforeach
                </ul>
            @elseif ($c['kind'] === 'timeline')
                @php
                    $n = count($c['series']); $max = max(1, max(array_column($c['series'], 'value'))); $bw = 600 / $n;
                @endphp
                <svg class="dd-widget__bars" viewBox="0 0 600 120" role="img" aria-label="{{ $w['name'] }}: {{ $n }} points from {{ $c['series'][0]['label'] }} to {{ $c['series'][$n - 1]['label'] }}, peak {{ number_format($max) }}">
                    <line x1="0" x2="600" y1="100" y2="100" class="dd-emchart__grid"/>
                    @foreach ($c['series'] as $k => $p)
                        @php $h = $p['value'] / $max * 96; @endphp
                        <rect x="{{ round($k * $bw + $bw * 0.12, 2) }}" y="{{ round(100 - $h, 2) }}" width="{{ round($bw * 0.76, 2) }}" height="{{ round($h, 2) }}" rx="1.5" fill="var(--dd-accent)"><title>{{ $p['label'] }}: {{ number_format($p['value']) }}</title></rect>
                    @endforeach
                    <text x="0" y="116" class="dd-emchart__tick">{{ $c['series'][0]['label'] }}</text>
                    <text x="600" y="116" text-anchor="end" class="dd-emchart__tick">{{ $c['series'][$n - 1]['label'] }}</text>
                </svg>
            @endif
            @if ($c['kind'] === 'table')
                @include('barracuda._widget_table', ['t' => $t])
            @else
                <details class="dd-emchart__data"><summary>View as a table</summary>@include('barracuda._widget_table', ['t' => $t])</details>
            @endif
        @endif
    </div>
@empty
    <p class="ui-muted">Barracuda returned no widgets for this report.</p>
@endforelse
