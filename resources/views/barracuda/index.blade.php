@extends('layouts.app')

@section('content')
@php $counts = $data['alert_counts']; @endphp
<div class="ui-page">
    <x-ui.page-header title="Barracuda security" subtitle="Your Barracuda products, open alerts and email protection. Read-only: use the request buttons to ask our team for a change.">
        <x-slot name="actions">
            @if ($portalUrl)
                <x-ui.button :href="$portalUrl" variant="primary" target="_blank" rel="noopener noreferrer"><x-ui.icon name="external" :size="16" /> Manage my quarantined email</x-ui.button>
            @endif
        </x-slot>
    </x-ui.page-header>

    @if (session('status'))<x-ui.alert variant="success">{{ session('status') }}</x-ui.alert>@endif

    <div class="ui-toolbar">
        @if ($clients->count() > 1)
            <form method="GET" action="{{ route('barracuda.index') }}">
                <label for="bc-client" class="sr-only">Account</label>
                <select id="bc-client" name="client" class="dd-input" style="flex:0 1 18rem;" data-autosubmit>
                    @foreach ($clients as $c)<option value="{{ $c->id }}" @selected($c->id === $client->id)>{{ $c->business_name }}</option>@endforeach
                </select>
                <noscript><x-ui.button type="submit" variant="primary">Show</x-ui.button></noscript>
            </form>
        @endif
    </div>

    @include('barracuda._tabs', ['tabs' => $tabs, 'tab' => $tab, 'tabUrl' => fn ($k) => route('barracuda.index', ['client' => $client->id, 'tab' => $k])])

    @if ($tab === 'overview')
        @if ($show['products'])
            <div class="ui-stat-grid" style="margin-bottom:1.5rem;">
                <x-ui.stat label="Products" :value="$data['products']->count()" />
                <x-ui.stat label="Need attention" :value="$data['products']->whereIn('state', ['Unhealthy', 'ActivationFailed', 'NotConfigured'])->count()" :variant="$data['products']->whereIn('state', ['Unhealthy', 'ActivationFailed', 'NotConfigured'])->count() ? 'warning' : null" />
        
        @if ($show['alerts'])<x-ui.stat label="Open alerts" :value="array_sum($counts)" :variant="\App\Services\Barracuda\BarracudaOverview::severeAlerts($counts) ? 'warning' : null" />@endif
            </div>
            <x-ui.card title="Products" :description="$client->business_name" :flush="true" style="margin-bottom:1rem;">@include('barracuda._products')</x-ui.card>
        @endif

        @if ($show['alerts'])
            <x-ui.card title="Open alerts" style="margin-bottom:1rem;">@include('barracuda._alerts', ['filterUrl' => route('barracuda.index'), 'filterQuery' => ['client' => $client->id, 'tab' => 'overview']])</x-ui.card>
        @endif
        @if ($requestTypes !== [])
            <x-ui.card title="Ask our team" description="Barracuda changes are made by our support team. Each button opens a short form that creates a support ticket." style="margin-bottom:1rem;">
                <div class="ui-cluster">
                    @foreach ($requestTypes as $type => $label)
                        <x-ui.button :href="route('barracuda.request', ['type' => $type, 'client' => $client->id])" variant="secondary">{{ $label }}</x-ui.button>
                    @endforeach
                </div>
            </x-ui.card>
        @endif
    @elseif (in_array($tab, ['email', 'backup', 'other'], true))
        @include('barracuda._tab_products', ['data' => $data, 'tab' => $tab, 'showStats' => $show['stats'], 'showReports' => $show['reports']])
    @elseif ($tab === 'requests')
        @if ($requestTypes !== [])
            <x-ui.card title="Your recent requests" :flush="true">
                <x-ui.table>
                    <thead><tr><th>When</th><th>Request</th><th>Summary</th></tr></thead>
                    <tbody>
                        @forelse ($ownRequests as $r)
                            <tr><td>{{ $r->created_at?->format('Y-m-d H:i') }}</td><td>{{ $r->typeLabel() }}</td><td>{{ $r->summary }}</td></tr>
                        @empty
                            <x-ui.table-empty :colspan="3">You have not raised any requests yet.</x-ui.table-empty>
                        @endforelse
                    </tbody>
                </x-ui.table>
            </x-ui.card>
        @endif
    @endif
</div>
@endsection
