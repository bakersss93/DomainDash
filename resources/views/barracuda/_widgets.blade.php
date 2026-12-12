{{-- Generic rendering of report widgets. Needs $widgets (list of {name,data}). --}}
@forelse ($widgets as $w)
    @php $t = \App\Services\Barracuda\BarracudaWidgets::table($w); @endphp
    <div class="ui-stack" style="margin-bottom:1.25rem;">
        <h3 style="font-size:var(--dd-text-sm);font-weight:600;margin:0;">{{ $w['name'] }}</h3>
        @if ($t['rows'] === [])
            <p class="ui-muted" style="font-size:var(--dd-text-sm);margin:0;">No data for this period.</p>
        @else
            <x-ui.table>
                <thead><tr>@foreach ($t['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
                <tbody>
                    @foreach ($t['rows'] as $row)<tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach
                </tbody>
            </x-ui.table>
            @if ($t['truncated'])<p class="ui-muted" style="font-size:var(--dd-text-xs);margin:0;">Only the first {{ \App\Services\Barracuda\BarracudaWidgets::MAX_ROWS }} rows are shown.</p>@endif
        @endif
    </div>
@empty
    <p class="ui-muted">Barracuda returned no widgets for this report.</p>
@endforelse
