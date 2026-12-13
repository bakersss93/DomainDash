{{-- Needs $data['email'] (source, egd, widgets, synced_at, domains) or null. --}}
@php $email = $data['email']; $labels = ['allowed' => 'Delivered', 'blocked' => 'Blocked', 'quarantined' => 'Quarantined', 'deferred' => 'Deferred']; @endphp
@if ($email === null)
    <x-ui.empty-state title="Email statistics are not available for this account" text="Barracuda does not provide email figures for this account yet. If you expected them, ask your support team." />
@elseif ($email['source'] === 'egd')
    @php $in = $email['egd']['inbound']; $out = $email['egd']['outbound']; @endphp
    <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-bottom:1rem;">Last {{ $email['egd']['count'] }} days, from Email Gateway Defense{{ $email['synced_at'] ? ', updated '.$email['synced_at']->diffForHumans() : '' }}.</p>
    <div class="ui-stat-grid" style="margin-bottom:1rem;">
        <x-ui.stat label="Inbound messages" :value="number_format($in['total'])" />
        @foreach ($labels as $k => $label)<x-ui.stat :label="$label" :value="number_format($in['actions'][$k] ?? 0)" :variant="in_array($k, ['blocked', 'quarantined']) && ($in['actions'][$k] ?? 0) > 0 ? 'warning' : null" hint="Inbound" />@endforeach
        <x-ui.stat label="Outbound messages" :value="number_format($out['total'])" />
    </div>
    @if (! empty($in['threats']))
        <x-ui.table>
            <thead><tr><th>Blocked or quarantined by type</th><th class="is-numeric">Messages</th></tr></thead>
            <tbody>@foreach (array_slice($in['threats'], 0, 8, true) as $threat => $n)<tr><td>{{ ucfirst(str_replace('_', ' ', $threat)) }}</td><td class="is-numeric">{{ number_format($n) }}</td></tr>@endforeach</tbody>
        </x-ui.table>
    @endif
    @if (! empty($email['domains']))
        <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-top:1rem;">Protected domains: {{ collect($email['domains'])->pluck('name')->take(12)->implode(', ') }}{{ count($email['domains']) > 12 ? ' and '.(count($email['domains']) - 12).' more' : '' }}.</p>
    @endif
@else
    <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-bottom:1rem;">From the Barracuda Value report (last 30 days){{ $email['synced_at'] ? ', updated '.$email['synced_at']->diffForHumans() : '' }}.</p>
    @include('barracuda._widgets', ['widgets' => $email['widgets']])
@endif
