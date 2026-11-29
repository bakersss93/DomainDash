@extends('layouts.app')

@section('content')
@php $state = $data['state']; @endphp
<div class="ui-page">
    <x-ui.page-header :title="$client->business_name" subtitle="Microsoft 365 licences">
        <x-slot name="actions">
            <x-ui.button :href="route('admin.m365.index')" variant="secondary">All clients</x-ui.button>
            @can('sync.run')
                <form method="POST" action="{{ route('admin.m365.sync.client', $client) }}">@csrf
                    <x-ui.button type="submit" :disabled="! $authorised">Sync now</x-ui.button>
                </form>
            @endcan
        </x-slot>
    </x-ui.page-header>

    @if ($state?->consent_status === 'missing')
        <x-ui.alert variant="danger" title="Consent missing for this tenant">
            The customer tenant has not granted consent to the app. An Administrator can use "Grant consent" in Settings &rsaquo; Microsoft Partner &rsaquo; Licensing. It needs the Cloud Application Administrator or Application Administrator role in this customer's GDAP relationship, or the customer's own admin.
            <x-ui.error-help :article="\App\Support\Help\HelpHint::LICENSING" />
        </x-ui.alert>
    @elseif ($state?->last_error_reason)
        <x-ui.alert variant="danger" title="Last sync failed">{{ \App\Support\Help\HelpHint::strip($state->last_error) }}@if ($state->retry_after) (Microsoft asked to retry after {{ $state->retry_after }} seconds.)@endif <x-ui.error-help :article="\App\Support\Help\HelpHint::LICENSING" /></x-ui.alert>
    @endif
    <p class="ui-muted" style="font-size:13px;margin-bottom:1rem;">
        Tenant <span style="font-family:monospace;">{{ $client->microsoft_tenant_id }}</span>
        @if ($state?->last_success_at) &middot; last successful sync {{ $state->last_success_at->diffForHumans() }} @else &middot; not read yet @endif
        &middot; {{ $data['licensed_users'] }} licensed {{ \Illuminate\Support\Str::plural('user', $data['licensed_users']) }}
    </p>

    @php $summary = $data['summary']; @endphp
    @include('m365._summary')

    <x-ui.card title="Licence packages" :flush="true">
        @if ($canBilling)
            <x-slot name="actions">
                <form method="POST" action="{{ route('admin.m365.billing.refresh', $client) }}">@csrf
                    <x-ui.button type="submit" size="sm" variant="secondary" :disabled="(bool) $haloProblem" title="{{ $haloProblem }}">Refresh billed quantities</x-ui.button>
                </form>
            </x-slot>
        @endif
        @include('m365._packages', ['subscriptions' => $data['subscriptions'], 'billing' => $data['billing'], 'links' => $data['links']])
    </x-ui.card>
    @if ($canBilling && $haloProblem)
        <p class="ui-muted" style="font-size:13px;margin-top:6px;">HaloPSA billing comparison unavailable: {{ $haloProblem }}</p>
    @endif

    <x-ui.card title="Users and licences" description="Users that hold at least one licence." style="margin-top:1rem;">
        @include('m365._matrix', ['users' => $data['users'], 'subscriptions' => $data['subscriptions'], 'names' => $data['names'], 'searchUrl' => route('admin.m365.show', $client)])
    </x-ui.card>
</div>

@if ($canBilling && ! $haloProblem)
<div id="m365-link-modal" hidden style="position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:50;align-items:center;justify-content:center;padding:1rem;" role="dialog" aria-modal="true" aria-labelledby="m365-link-title">
    <div class="ui-card" style="max-width:34rem;width:100%;padding:1.25rem;">
        <h2 class="ui-card__title" id="m365-link-title">Link to a HaloPSA recurring invoice line</h2>
        <p class="ui-muted" id="m365-link-sku" style="font-size:13px;"></p>
        <p id="m365-link-msg" class="ui-muted" style="font-size:13px;">Loading this client's recurring invoices...</p>
        <label for="m365-inv">Recurring invoice</label>
        <select id="m365-inv" class="dd-input" style="width:100%;"></select>
        <label for="m365-line" style="margin-top:8px;display:block;">Line</label>
        <select id="m365-line" class="dd-input" style="width:100%;"></select>
        <div style="display:flex;gap:8px;justify-content:flex-end;margin-top:1rem;">
            <x-ui.button variant="secondary" id="m365-link-cancel">Cancel</x-ui.button>
            <x-ui.button id="m365-link-save">Save link</x-ui.button>
        </div>
    </div>
</div>
<script>
(function () {
    var modal = document.getElementById('m365-link-modal'), inv = document.getElementById('m365-inv'), line = document.getElementById('m365-line');
    var msg = document.getElementById('m365-link-msg'), sku = null, data = null;
    var csrf = document.querySelector('meta[name="csrf-token"]'); csrf = csrf ? csrf.content : '';
    function lines() {
        line.innerHTML = '';
        var i = (data || []).find(function (x) { return String(x.id) === inv.value; });
        ((i && i.lines) || []).forEach(function (l) {
            var o = document.createElement('option'); o.value = l.id;
            o.textContent = l.label + (l.quantity !== null ? ' (qty ' + l.quantity + ')' : '') + (l.inactive ? ' [inactive]' : '');
            line.appendChild(o);
        });
    }
    function open(btn) {
        sku = btn.getAttribute('data-m365-link');
        document.getElementById('m365-link-sku').textContent = btn.getAttribute('data-name');
        modal.hidden = false; modal.style.display = 'flex'; msg.textContent = "Loading this client's recurring invoices...";
        fetch(@json(route('admin.m365.halo.lines', $client)), {headers: {'Accept': 'application/json'}, credentials: 'same-origin'})
            .then(function (r) { return r.json().then(function (j) { return [r.ok, j]; }); })
            .then(function (res) {
                if (!res[0]) { msg.textContent = res[1].error || 'Could not load HaloPSA data.'; return; }
                data = res[1].invoices; inv.innerHTML = '';
                data.forEach(function (i) { var o = document.createElement('option'); o.value = i.id; o.textContent = i.name + (i.contract_ref ? ' - ' + i.contract_ref : ''); inv.appendChild(o); });
                msg.textContent = data.length ? 'Pick the line that bills this package.' : 'This client has no recurring invoices in HaloPSA.';
                lines();
            }).catch(function () { msg.textContent = 'Could not load HaloPSA data.'; });
    }
    function close() { modal.hidden = true; modal.style.display = 'none'; }
    document.querySelectorAll('[data-m365-link]').forEach(function (b) { b.addEventListener('click', function () { open(b); }); });
    inv.addEventListener('change', lines);
    document.getElementById('m365-link-cancel').addEventListener('click', close);
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
    document.getElementById('m365-link-save').addEventListener('click', function () {
        if (!inv.value || !line.value) { msg.textContent = 'Choose an invoice and a line.'; return; }
        fetch(@json(url('admin/services/microsoft-365/'.$client->id.'/billing')) + '/' + encodeURIComponent(sku), {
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
