@extends('layouts.app')

@section('content')
@php
    $account = $data['account'];
    $statusLabels = ['linked' => ['Linked', 'success'], 'unlinked' => ['Not linked', 'warning'], 'line_inactive' => ['Linked line inactive', 'warning'],
        'not_active' => ['Billed, product not active', 'danger'], 'quantity_mismatch' => ['Quantity differs', 'danger'], 'none' => ['No product', 'neutral']];
    $counts = $data['alert_counts'];
@endphp
<div class="ui-page">
    <x-ui.page-header :title="$client->business_name" subtitle="Barracuda email security">
        <x-slot name="actions">
            <x-ui.button :href="route('admin.barracuda.index')" variant="secondary">All clients</x-ui.button>
            @can('sync.run')
                <form method="POST" action="{{ route('admin.barracuda.sync.client', $client) }}">@csrf
                    <x-ui.button type="submit">Sync now</x-ui.button>
                </form>
            @endcan
        </x-slot>
    </x-ui.page-header>

    @if ($account->last_error)
        <x-ui.alert variant="danger" title="Last sync failed">{{ \App\Support\Help\HelpHint::strip($account->last_error) }} <x-ui.error-help :article="\App\Support\Help\HelpHint::BARRACUDA" /></x-ui.alert>
    @endif
    <p class="ui-muted" style="font-size:var(--dd-text-sm);margin-bottom:1rem;">
        Account <span class="ui-mono">{{ $account->account_id }}</span> ({{ $account->displayName() }})
        @if ($account->last_success_at) &middot; last successful sync {{ $account->last_success_at->diffForHumans() }} @else &middot; not read yet @endif
        @if ($portalUrl) &middot; <a href="{{ $portalUrl }}" target="_blank" rel="noopener noreferrer">Quarantine portal</a>@endif
    </p>

    <div class="ui-stat-grid" style="margin-bottom:1.5rem;">
        <x-ui.stat label="Products" :value="$data['products']->count()" />
        <x-ui.stat label="Unhealthy" :value="$data['products']->whereIn('state', ['Unhealthy', 'ActivationFailed'])->count()" :variant="$data['products']->whereIn('state', ['Unhealthy', 'ActivationFailed'])->count() ? 'warning' : null" />
        <x-ui.stat label="Critical / high alerts" :value="\App\Services\Barracuda\BarracudaOverview::severeAlerts($counts)" :variant="\App\Services\Barracuda\BarracudaOverview::severeAlerts($counts) ? 'warning' : null" />
        <x-ui.stat label="Open alerts (30 days)" :value="array_sum($counts)" />
    </div>

    @if ($canBilling)
        <x-ui.card title="HaloPSA billing" description="Link each active product to the HaloPSA recurring invoice line that bills it. Staff only." :flush="true" style="margin-bottom:1rem;">
            <x-slot name="actions">
                <form method="POST" action="{{ route('admin.barracuda.billing.refresh', $client) }}">@csrf
                    <x-ui.button type="submit" size="sm" variant="secondary" :disabled="(bool) $haloProblem" title="{{ $haloProblem }}">Refresh from HaloPSA</x-ui.button>
                </form>
            </x-slot>
            <x-ui.table>
                <thead><tr><th>Product</th><th>Status</th><th>HaloPSA line</th><th class="is-numeric">Billed</th><th class="is-numeric">Reported users</th><th>Action</th></tr></thead>
                <tbody>
                    @forelse ($billingRows as $r)
                        @php [$sl, $sv] = $statusLabels[$r['status']] ?? [$r['status'], 'neutral']; $link = $r['link']; @endphp
                        <tr>
                            <td><strong>{{ $r['name'] }}</strong>@if ($r['trial']) <x-ui.badge variant="info">Trial</x-ui.badge>@endif<div class="dd-set-help">{{ $r['state'] ? (config('barracuda.states.'.$r['state'])[0] ?? $r['state']) : 'No longer reported by Barracuda' }}</div></td>
                            <td><x-ui.badge :variant="$sv">{{ $sl }}</x-ui.badge>@if ($link?->billing_error)<div class="dd-set-help">{{ $link->billing_error }}</div>@endif</td>
                            <td>@if ($link){{ $link->halo_line_label }}<div class="dd-set-help">{{ $link->halo_recurring_invoice_name }}</div>@else<span class="ui-muted">-</span>@endif</td>
                            <td class="is-numeric">{{ $r['billed'] ?? '-' }}</td>
                            <td class="is-numeric">{{ $r['reported'] ?? '-' }}</td>
                            <td>
                                <div class="ui-cluster">
                                    <x-ui.button size="sm" variant="secondary" data-barracuda-link="{{ $r['product'] }}" data-name="{{ $r['name'] }}" :disabled="(bool) $haloProblem || ! $r['state']">{{ $link ? 'Change' : 'Link' }}</x-ui.button>
                                    @if ($link)
                                        <form method="POST" action="{{ route('admin.barracuda.billing.unlink', [$client, $r['product']]) }}" onsubmit="return confirm('Remove this billing link?');">@csrf @method('DELETE')
                                            <x-ui.button type="submit" size="sm" variant="danger">Unlink</x-ui.button>
                                        </form>
                                        @if ($r['reported'] !== null)
                                            <form method="POST" action="{{ route('admin.barracuda.billing.push', [$client, $r['product']]) }}" onsubmit="return confirm('Set the HaloPSA line quantity to {{ $r['reported'] }}?');">@csrf
                                                <input type="hidden" name="confirm" value="1">
                                                <x-ui.button type="submit" size="sm" variant="secondary">Set HaloPSA to {{ $r['reported'] }}</x-ui.button>
                                            </form>
                                        @endif
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <x-ui.table-empty :colspan="6">No products to bill yet.</x-ui.table-empty>
                    @endforelse
                </tbody>
            </x-ui.table>
        </x-ui.card>
        <p class="ui-muted" style="font-size:var(--dd-text-sm);margin:-0.25rem 0 1rem;">
            @if ($haloProblem) HaloPSA billing comparison unavailable: {{ $haloProblem }}
            @else Barracuda reports no seat or licence counts, so only the link and its status are compared unless a report carries a user count. @endif
        </p>
    @endif

    <x-ui.card title="Products" :flush="true" style="margin-bottom:1rem;">@include('barracuda._products')</x-ui.card>
    <x-ui.card title="Open alerts" style="margin-bottom:1rem;">@include('barracuda._alerts', ['filterUrl' => route('admin.barracuda.show', $client), 'filterQuery' => []])</x-ui.card>
    <x-ui.card title="Email statistics" style="margin-bottom:1rem;">@include('barracuda._email')</x-ui.card>
    @include('barracuda._reports')

    <x-ui.card title="Customer requests" description="Requests raised by this client's users (each one is a HaloPSA ticket)." :flush="true">
        <x-ui.table>
            <thead><tr><th>When</th><th>Type</th><th>Summary</th><th>By</th><th>Ticket</th></tr></thead>
            <tbody>
                @forelse ($data['requests'] as $r)
                    <tr><td>{{ $r->created_at?->format('Y-m-d H:i') }}</td><td>{{ $r->typeLabel() }}</td><td>{{ $r->summary }}</td><td>{{ $r->user?->name ?? '-' }}</td><td>{{ $r->halo_ticket_id ? '#'.$r->halo_ticket_id : '-' }}</td></tr>
                @empty
                    <x-ui.table-empty :colspan="5">No requests yet.</x-ui.table-empty>
                @endforelse
            </tbody>
        </x-ui.table>
    </x-ui.card>
</div>

@if ($canBilling && ! $haloProblem)
<x-ui.modal id="barracuda-link-modal" title="Link to a HaloPSA recurring invoice line">
    <div style="padding:0 1.25rem 1.25rem;">
        <p class="ui-muted" id="barracuda-link-name" style="font-size:var(--dd-text-sm);"></p>
        <p id="barracuda-link-msg" class="ui-muted" style="font-size:var(--dd-text-sm);">Loading this client's recurring invoices...</p>
        <label for="barracuda-inv">Recurring invoice</label>
        <select id="barracuda-inv" class="dd-input" style="width:100%;"></select>
        <label for="barracuda-line" style="margin-top:0.5rem;display:block;">Line</label>
        <select id="barracuda-line" class="dd-input" style="width:100%;"></select>
    </div>
    <x-slot name="footer">
        <x-ui.button variant="secondary" data-modal-close>Cancel</x-ui.button>
        <x-ui.button id="barracuda-link-save">Save link</x-ui.button>
    </x-slot>
</x-ui.modal>
<script>
(function () {
    var modal = document.getElementById('barracuda-link-modal'), inv = document.getElementById('barracuda-inv'), line = document.getElementById('barracuda-line');
    var msg = document.getElementById('barracuda-link-msg'), product = null, data = null;
    var base = @json(url('admin/services/barracuda/'.$client->id));
    var csrf = document.querySelector('meta[name="csrf-token"]'); csrf = csrf ? csrf.content : '';
    function lines() {
        line.innerHTML = '';
        var i = (data || []).find(function (x) { return String(x.id) === inv.value; });
        ((i && i.lines) || []).forEach(function (l) {
            var o = document.createElement('option'); o.value = l.id;
            o.textContent = (l.suggested ? '* ' : '') + l.label + (l.quantity !== null ? ' (qty ' + l.quantity + ')' : '') + (l.inactive ? ' [inactive]' : '');
            line.appendChild(o);
        });
    }
    function open(btn) {
        product = btn.getAttribute('data-barracuda-link');
        document.getElementById('barracuda-link-name').textContent = btn.getAttribute('data-name');
        modal.style.display = 'flex'; msg.textContent = "Loading this client's recurring invoices...";
        fetch(base + '/halo/lines/' + encodeURIComponent(product), {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
            .then(function (res) {
                if (!res[0]) { msg.textContent = res[1].error || 'Could not load HaloPSA data.'; return; }
                data = res[1].invoices; inv.innerHTML = '';
                data.forEach(function (i) { var o = document.createElement('option'); o.value = i.id; o.textContent = i.name + (i.contract_ref ? ' - ' + i.contract_ref : ''); inv.appendChild(o); });
                msg.textContent = data.length ? 'Pick the line that bills this product (* = matches your hint).' : 'This client has no recurring invoices in HaloPSA.';
                lines();
            }).catch(function () { msg.textContent = 'Could not load HaloPSA data.'; });
    }
    document.querySelectorAll('[data-barracuda-link]').forEach(function (b) { b.addEventListener('click', function () { open(b); }); });
    inv.addEventListener('change', lines);
    document.getElementById('barracuda-link-save').addEventListener('click', function () {
        if (!inv.value || !line.value) { msg.textContent = 'Choose an invoice and a line.'; return; }
        fetch(base + '/billing/' + encodeURIComponent(product), {
            method: 'PUT', credentials: 'same-origin',
            headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf},
            body: JSON.stringify({recurring_invoice_id: parseInt(inv.value, 10), line_id: parseInt(line.value, 10)})
        }).then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
          .then(function (res) { if (res[0]) { location.reload(); } else { msg.textContent = res[1].error || 'Could not save the link.'; } })
          .catch(function () { msg.textContent = 'Could not save the link.'; });
    });
})();
</script>
@endif
@endsection
