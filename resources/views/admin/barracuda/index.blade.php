@extends('layouts.app')

@section('content')
<div class="ui-page">
    <x-ui.page-header title="Barracuda" subtitle="Product health, open alerts and email security for every client with a mapped Barracuda account." />

    @if (! $configured)
        <x-ui.alert variant="warning" title="The Barracuda connection is not set up yet">
            @role('Administrator')<a href="{{ route('admin.settings.area', ['area' => 'barracuda', 'tab' => 'connection']) }}">Open Settings &rsaquo; Barracuda</a>@endrole
        </x-ui.alert>
    @endif

    @if ($billingTotals)
        <x-ui.alert :variant="$billingTotals['flagged'] > 0 ? 'warning' : 'success'" title="HaloPSA billing comparison">
            @if ($billingTotals['flagged'] > 0)
                {{ $billingTotals['flagged'] }} Barracuda {{ \Illuminate\Support\Str::plural('product', $billingTotals['flagged']) }} across {{ $billingTotals['clients'] }} {{ \Illuminate\Support\Str::plural('client', $billingTotals['clients']) }} need a look (not billed, billed but not active, or inactive line).
            @else
                No linked Barracuda product is flagged.
            @endif
            {{ $billingTotals['unlinked'] }} active {{ \Illuminate\Support\Str::plural('product', $billingTotals['unlinked']) }} not linked to a HaloPSA line yet.
        </x-ui.alert>
    @endif

    <div class="ui-toolbar">
        <form method="GET" action="{{ route('admin.barracuda.index') }}" class="flex flex-1 flex-wrap items-center gap-2">
            <label for="bc-q" class="sr-only">Search clients</label>
            <input id="bc-q" type="search" name="q" value="{{ $q }}" class="dd-input" style="flex:0 1 18rem;" placeholder="Search client or account" maxlength="100">
            <x-ui.button type="submit" variant="primary">Search</x-ui.button>
            @if ($lastRun)<span class="ui-muted" style="font-size:var(--dd-text-sm);">Last full sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}</span>@endif
        </form>
        @can('sync.run')
            <form method="POST" action="{{ route('admin.barracuda.sync') }}">@csrf
                <x-ui.button type="submit" variant="secondary" :disabled="! $configured"><x-ui.icon name="refresh" :size="16" /> Sync all now</x-ui.button>
            </form>
        @endcan
    </div>

    <x-ui.card :flush="true">
        <x-ui.table>
            <thead>
                <tr>
                    <th>Client</th>
                    <th class="is-numeric">Products</th>
                    <th>Health</th>
                    <th>Open alerts</th>
                    @if ($canBilling)<th>Billing</th>@endif
                    <th>Last sync</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $r)
                    @php $a = $r['account']; $al = $r['alerts']; @endphp
                    <tr>
                        <td><a href="{{ route('admin.barracuda.show', $r['client']) }}"><strong>{{ $r['client']->business_name }}</strong></a><div class="dd-set-help">{{ $a->displayName() }} · {{ $a->account_id }}</div></td>
                        @if ($r['synced'])
                            <td class="is-numeric">{{ $r['products'] }}</td>
                            <td>
                                <div class="flex flex-wrap items-center gap-1">
                                    @if ($r['unhealthy'] > 0)<x-ui.badge variant="danger">{{ $r['unhealthy'] }} unhealthy</x-ui.badge>@endif
                                    @if ($r['healthy'] > 0)<x-ui.badge variant="success">{{ $r['healthy'] }} healthy</x-ui.badge>@endif
                                    @if ($r['unhealthy'] === 0 && $r['healthy'] === 0)<span class="ui-muted">-</span>@endif
                                </div>
                            </td>
                            <td>
                                @if ($r['alert_total'] === 0)<span class="ui-muted">None</span>
                                @else
                                    <div class="flex flex-wrap items-center gap-1">
                                        @foreach (['Critical' => 'danger', 'High' => 'danger', 'Medium' => 'warning', 'Low' => 'info'] as $sev => $variant)
                                            @if (($al[$sev] ?? 0) > 0)<x-ui.badge :variant="$variant">{{ $al[$sev] }} {{ strtolower($sev) }}</x-ui.badge>@endif
                                        @endforeach
                                    </div>
                                @endif
                            </td>
                        @else
                            <td colspan="3" class="ui-muted">Not read yet</td>
                        @endif
                        @if ($canBilling)
                            <td>
                                @if ($r['billing'] && $r['billing']['flagged'] > 0)<x-ui.badge variant="warning">{{ $r['billing']['flagged'] }} to check</x-ui.badge>
                                @elseif ($r['billing'] && $r['billing']['unlinked'] > 0)<x-ui.badge variant="neutral">{{ $r['billing']['unlinked'] }} not linked</x-ui.badge>
                                @elseif ($r['billing'] && $r['billing']['linked'] > 0)<span class="ui-muted">OK</span>
                                @else<span class="ui-muted">-</span>@endif
                            </td>
                        @endif
                        <td>
                            @if ($a->last_error)<x-ui.badge variant="danger" title="{{ \App\Support\Help\HelpHint::strip($a->last_error) }}">Sync error</x-ui.badge><x-ui.error-help :article="\App\Support\Help\HelpHint::BARRACUDA" />
                            @else {{ $a->last_success_at?->diffForHumans() ?? 'Never' }} @endif
                        </td>
                    </tr>
                @empty
                    <x-ui.table-empty :colspan="$canBilling ? 6 : 5">No clients have a Barracuda account mapped{{ $q !== '' ? ' (or none match the search)' : '' }}. Map accounts in Settings &rsaquo; Barracuda &rsaquo; Accounts.</x-ui.table-empty>
                @endforelse
            </tbody>
        </x-ui.table>
    </x-ui.card>
</div>
@endsection
