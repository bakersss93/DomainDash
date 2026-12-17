<x-ui.table>
    <thead><tr>@foreach ($t['columns'] as $c)<th>{{ $c }}</th>@endforeach</tr></thead>
    <tbody>
        @foreach ($t['rows'] as $row)<tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach
    </tbody>
</x-ui.table>
@if ($t['truncated'])<p class="ui-muted" style="font-size:var(--dd-text-xs);margin:0;">Only the first {{ \App\Services\Barracuda\BarracudaWidgets::MAX_ROWS }} rows are shown.</p>@endif
