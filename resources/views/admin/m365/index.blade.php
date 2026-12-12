@extends('layouts.app')

@section('content')
<div class="ui-page">
    <x-ui.page-header title="Microsoft 365" subtitle="Licence packages and assignments for every client with a mapped Microsoft tenant." />

    @if (! $authorised)
        <x-ui.alert variant="warning" title="Licensing is not authorised yet">
            A partner administrator must authorise it first.
            @role('Administrator')<a href="{{ route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']) }}">Open Settings &rsaquo; Microsoft Partner &rsaquo; Licensing</a>@endrole
        </x-ui.alert>
    @endif

    @if ($billingTotals)
        <x-ui.alert :variant="$billingTotals['mismatches'] > 0 ? 'warning' : 'success'" title="HaloPSA billing comparison">
            @if ($billingTotals['mismatches'] > 0)
                {{ $billingTotals['mismatches'] }} licence {{ \Illuminate\Support\Str::plural('package', $billingTotals['mismatches']) }} across {{ $billingTotals['clients'] }} {{ \Illuminate\Support\Str::plural('client', $billingTotals['clients']) }} are billed a different quantity than purchased.
            @else
                No billed quantity differs from the purchased quantity among linked packages.
            @endif
            {{ $billingTotals['unlinked'] }} {{ \Illuminate\Support\Str::plural('package', $billingTotals['unlinked']) }} not linked to a HaloPSA line yet.
        </x-ui.alert>
    @endif

    <div class="ui-toolbar">
        <form method="GET" action="{{ route('admin.m365.index') }}" class="flex flex-1 flex-wrap items-center gap-2">
            <label for="m365-q" class="sr-only">Search clients</label>
            <input id="m365-q" type="search" name="q" value="{{ $q }}" class="dd-input" style="flex:0 1 18rem;" placeholder="Search client or tenant ID" maxlength="100">
            <label for="m365-f" class="sr-only">Filter</label>
            <select id="m365-f" name="filter" class="dd-input" style="flex:0 1 14rem;">
                <option value="">All clients</option>
                <option value="warnings" @selected($onlyWarnings)>With warnings</option>
            </select>
            <x-ui.button type="submit" variant="primary">Filter</x-ui.button>
            @if ($lastRun)<span class="ui-muted" style="font-size:var(--dd-text-sm);">Last full sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}</span>@endif
        </form>

        @can('sync.run')
            <form method="POST" action="{{ route('admin.m365.sync') }}">@csrf
                <x-ui.button type="submit" variant="secondary" :disabled="! $authorised"><x-ui.icon name="refresh" :size="16" /> Sync all now</x-ui.button>
            </form>
        @endcan
    </div>

    <x-ui.card :flush="true">
        <x-ui.table>
            <thead>
                <tr>
                    <th>Client</th><th>Tenant</th>
                    <th class="is-numeric">Packages</th>
                    <th class="is-numeric">Purchased</th>
                    <th class="is-numeric">Assigned</th>
                    <th class="is-numeric">Available</th>
                    <th>Warnings</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $r)
                    @php $c = $r['client']; $s = $r['summary']; $b = $r['billing']; $st = $r['state']; @endphp
                    <tr>
                        <td><a href="{{ route('admin.m365.show', $c) }}"><strong>{{ $c->business_name }}</strong></a></td>
                        <td style="font-family:monospace;font-size:12px;">{{ $c->microsoft_tenant_id }}</td>
                        @if ($r['synced'])
                            <td class="is-numeric">{{ $s['packages'] }}</td>
                            <td class="is-numeric">{{ number_format($s['total']) }}</td>
                            <td class="is-numeric">{{ number_format($s['assigned']) }}</td>
                            <td class="is-numeric">{{ number_format($s['available']) }}</td>
                        @else
                            <td colspan="4" class="ui-muted">Not read yet</td>
                        @endif
                        <td>
                            <div class="flex flex-wrap items-center gap-1">
                                @if ($st?->consent_status === 'missing')<x-ui.badge variant="danger">Consent missing</x-ui.badge>@endif
                                @if ($st?->last_error_reason && $st->consent_status !== 'missing')<x-ui.badge variant="danger" title="{{ \App\Support\Help\HelpHint::strip($st->last_error) }}">Sync error: {{ str_replace('_', ' ', $st->last_error_reason) }}</x-ui.badge><x-ui.error-help :article="\App\Support\Help\HelpHint::LICENSING" />@endif
                                @if ($s['suspended'] > 0)<x-ui.badge variant="warning">{{ $s['suspended'] }} suspended/warning</x-ui.badge>@endif
                                @if ($s['over_assigned'] > 0)<x-ui.badge variant="danger">{{ $s['over_assigned'] }} over-assigned</x-ui.badge>@endif
                                @if ($s['available'] > 0)<x-ui.badge variant="warning">{{ $s['available'] }} unassigned</x-ui.badge>@endif
                                @if ($s['disabled_licensed'] > 0)<x-ui.badge variant="warning">{{ $s['disabled_licensed'] }} disabled users licensed</x-ui.badge>@endif
                                @if ($canBilling && $b['mismatches'] > 0)<x-ui.badge variant="danger">{{ $b['mismatches'] }} billing {{ \Illuminate\Support\Str::plural('mismatch', $b['mismatches']) }}</x-ui.badge>@endif
                                @if ($r['warning_count'] === 0 && $r['synced'])<span class="ui-muted">None</span>@endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="ui-muted" style="text-align:center;padding:2rem;">No clients have a Microsoft tenant mapped{{ $q !== '' || $onlyWarnings ? ' (or none match the filter)' : '' }}. Map tenants in Settings &rsaquo; Microsoft Partner &rsaquo; Customer tenants.</td></tr>
                @endforelse
            </tbody>
        </x-ui.table>
    </x-ui.card>
</div>
@endsection
