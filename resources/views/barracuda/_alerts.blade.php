{{-- Needs $data (alerts, severity, range), $filterUrl and $filterQuery (extra hidden fields, e.g. client). --}}
@php $ranges = \App\Services\Barracuda\BarracudaOverview::ALERT_RANGES; @endphp
<form method="GET" action="{{ $filterUrl }}" class="ui-toolbar" style="margin-bottom:1rem;">
    @foreach (($filterQuery ?? []) as $k => $v)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endforeach
    <label for="bc-sev" class="sr-only">Severity</label>
    <select id="bc-sev" name="severity" class="ui-input ui-input--select">
        <option value="">All severities</option>
        @foreach (\App\Models\BarracudaAlert::SEVERITIES as $s)<option value="{{ $s }}" @selected($data['severity'] === $s)>{{ $s }}</option>@endforeach
    </select>
    <label for="bc-range" class="sr-only">Date range</label>
    <select id="bc-range" name="range" class="ui-input ui-input--select">
        @foreach ($ranges as $k => [$label])<option value="{{ $k }}" @selected($data['range'] === $k)>{{ $label }}</option>@endforeach
    </select>
    <x-ui.button type="submit" variant="secondary">Filter</x-ui.button>
</form>
<x-ui.table>
    <thead><tr><th>Time</th><th>Severity</th><th>Alert</th><th>Source</th><th></th></tr></thead>
    <tbody>
        @forelse ($data['alerts']->take(100) as $a)
            <tr>
                <td>{{ $a->alert_time?->format('Y-m-d H:i') ?? '-' }}</td>
                <td><x-ui.badge :variant="$a->variant()">{{ $a->severity }}</x-ui.badge></td>
                <td>
                    {{ $a->description ?? '-' }}
                    <div class="dd-set-help">{{ collect([$a->type, $a->category ? trim(preg_replace('/(?<!^)[A-Z]/', ' $0', $a->category)) : null, $a->status])->filter()->implode(' · ') }}</div>
                </td>
                <td>{{ $a->source ?? '-' }}</td>
                <td>@if ($link = $a->safeLink())<a href="{{ $link }}" target="_blank" rel="noopener noreferrer">Open in Barracuda</a>@endif</td>
            </tr>
        @empty
            <x-ui.table-empty :colspan="5">No open alerts for this filter.</x-ui.table-empty>
        @endforelse
    </tbody>
</x-ui.table>
@if ($data['alerts']->count() > 100)<p class="ui-muted" style="font-size:var(--dd-text-sm);">Showing the 100 most recent of {{ $data['alerts']->count() }}.</p>@endif
