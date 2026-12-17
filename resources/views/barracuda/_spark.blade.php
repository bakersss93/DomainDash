{{-- Sparkline + change chip for a stat tile. $points (SVG points), $delta (EmailChart::delta or null), $good ('up'|'down'|null: which direction is good news). --}}
@php
    $delta = $delta ?? null; $good = $good ?? null;
    $tone = $delta === null || $delta['dir'] === 'flat' || $good === null ? 'neutral' : ($delta['dir'] === $good ? 'good' : 'bad');
@endphp
<span class="dd-kpi__trend">
    @if (! empty($points))
        <svg class="dd-spark" viewBox="0 0 96 24" width="96" height="24" aria-hidden="true" focusable="false"><polyline points="{{ $points }}" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round"/></svg>
    @endif
    @if ($delta !== null)
        <span class="dd-delta dd-delta--{{ $tone }}"><span aria-hidden="true">{{ $delta['dir'] === 'up' ? '▲' : ($delta['dir'] === 'down' ? '▼' : '■') }}</span> {{ abs($delta['pct']) }}%<span class="ui-sr-only"> {{ $delta['dir'] === 'flat' ? 'no change' : ($delta['dir'] === 'up' ? 'up' : 'down') }} relative to the previous {{ $days }} days</span></span>
    @endif
</span>
