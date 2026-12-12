@extends('layouts.app')

@section('content')
@php
    $statusVariant = match($service->service_status) {
        'ACTIVE' => 'success', 'SUSPEND' => 'warning', 'INACTIVE' => 'danger', default => 'neutral',
    };
    $monoKeys = ['ServiceID','DirectoryID','NBNInstanceID','AVCID','CVCID','CopperPairID','NTDID','DataPortID','BillingProviderID','IPAddress'];
    $haloBilling = \App\Services\Halo\HaloBillingSettings::fromSettings();
    $haloState = $service->haloSyncState();
    [$haloLabel, $haloVariant] = match(true) {
        ! $haloBilling->enabled() => ['Billing sync off', 'neutral'],
        $haloState === 'error'    => ['Sync failed', 'danger'],
        $haloState === 'synced'   => ['Synced to Halo', 'success'],
        default                   => ['Not synced yet', 'warning'],
    };
@endphp
<div class="ui-page">
    <x-ui.page-header :title="$service->vocus_service_id ?? 'Internet Service'" :subtitle="$service->address_long">
        <x-slot name="actions">
            @if($service->service_status)<x-ui.badge :variant="$statusVariant">{{ $service->service_status }}</x-ui.badge>@endif
            @if($service->service_type)<x-ui.badge variant="info" :dot="false">{{ $service->service_type }}</x-ui.badge>@endif
            <x-ui.button :href="route('admin.services.internet')" variant="secondary">All services</x-ui.button>
        </x-slot>
    </x-ui.page-header>

    {{-- Pending transaction banner --}}
    @if($service->isPending())
        <x-ui.alert variant="warning" id="pending-banner" title="Transaction in progress">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    ID: <code class="ui-code">{{ $service->last_transaction_id }}</code>
                    &nbsp;·&nbsp; State: <strong id="txn-state">{{ $service->last_transaction_state }}</strong>
                    @if($service->last_polled_at)
                        &nbsp;·&nbsp; <span id="txn-checked">Last checked {{ $service->last_polled_at->diffForHumans() }}</span>
                    @endif
                </div>
                <x-ui.button id="poll-btn" size="sm" onclick="pollStatus()">Check status</x-ui.button>
            </div>
        </x-ui.alert>
    @endif

    {{-- Failed / expired transaction: show what Vocus said --}}
    @if(in_array($service->last_transaction_state, ['FAILED', 'EXPIRED', 'UNKNOWN', 'WITHDRAWN'], true))
        <x-ui.alert variant="danger" title="Vocus transaction {{ strtolower($service->last_transaction_state) }}">
            Transaction <code class="ui-code">{{ $service->last_transaction_id }}</code>
            @if($service->last_fault_code) · fault code <code class="ui-code">{{ $service->last_fault_code }}</code>@endif
            @if($service->last_fault_message)<div>{{ $service->last_fault_message }}</div>@endif
            @if(! $service->last_fault_code && ! $service->last_fault_message)<div>Vocus did not return a fault code or message. Quote the transaction ID when contacting Vocus support.</div>@endif
        </x-ui.alert>
    @endif

    {{-- Vocus sandbox: no stored transactions, so a real TransactionID answers TCAS-4300; simulate a state instead. --}}
    @if(($vocusSandbox ?? false) && $service->last_transaction_id)
        <x-ui.alert variant="info" id="sandbox-poll" title="Sandbox: check status (TCAS Get RESPONSE)">
            <p>The Vocus sandbox keeps no transactions, so real IDs answer TCAS-4300. Send a simulated state instead. The call is recorded for the certification checklist; this service is not changed.</p>
            <div class="flex flex-wrap gap-2" role="group" aria-label="Simulated transaction state">
                @foreach(\App\Http\Controllers\Admin\InternetController::SANDBOX_POLL_STATES as $simState)
                    <x-ui.button size="sm" variant="secondary" data-sandbox-state="{{ $simState }}">{{ $simState }}</x-ui.button>
                @endforeach
            </div>
        </x-ui.alert>
    @endif

    {{-- Inline poll result / error (replaces alert()) --}}
    <div id="txn-alert" aria-live="polite"></div>

    {{-- Client suggestion --}}
    @if($clientMatch && !$service->client_id)
        <x-ui.alert variant="info">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <span>This service may belong to <strong>{{ $clientMatch->business_name ?? $clientMatch->name }}</strong></span>
                <form method="POST" action="{{ route('admin.services.internet.assignClient', $service) }}">
                    @csrf
                    <input type="hidden" name="client_id" value="{{ $clientMatch->id }}">
                    <x-ui.button type="submit" size="sm">Link Client</x-ui.button>
                </form>
            </div>
        </x-ui.alert>
    @endif

    <div class="grid items-start gap-4 mb-4 lg:grid-cols-2">

        {{-- Live service details --}}
        <x-ui.card class="ui-card--stack" title="Live Service Details">
            @if($liveNotice)
                <x-ui.alert variant="info">{{ $liveNotice }}</x-ui.alert>
            @endif
            @if($liveError)
                <x-ui.alert variant="warning" title="Live details unavailable">{{ $liveError }}
                    <div class="ui-muted">Showing the details stored from the last successful sync or order.</div>
                </x-ui.alert>
            @endif
            @if($liveData)
                @php
                    // Get SERVICE response params (Product Catalogue FIBRE 4.2.2) with readable labels.
                    $fields = [
                        'ServiceID'         => 'Service ID',
                        'ServiceStatus'     => 'Status',
                        'ServiceScope'      => 'Scope',
                        'PlanID'            => 'Plan',
                        'ServiceType'       => 'Technology',
                        'ServiceLevel'      => 'Service Level',
                        'OrderType'         => 'Order Type',
                        'CustomerName'      => 'Customer',
                        'Phone'             => 'Phone',
                        'Username'          => 'PPPoE Username',
                        'AuthType'          => 'Authentication Type',
                        'IPAssignment'      => 'IP Type (assignment)',
                        'IPAddress'         => 'IP Address',
                        'DirectoryID'       => 'Directory ID',
                        'LocationReference' => 'Postcode',
                        'Reference'         => 'Customer Reference',
                        'Label'             => 'Label',
                        'NBNInstanceID'     => 'NBN Instance (PRI)',
                        'AVCID'             => 'AVC ID',
                        'CVCID'             => 'CVC ID',
                        'CSA'               => 'CSA',
                        'CTAG'              => 'C-Tag',
                        'STAG'              => 'S-Tag',
                        'RSPCTAG'           => 'RSP C-Tag',
                        'RSPSTAG'           => 'RSP S-Tag',
                        'CopperPairID'      => 'Copper Pair ID',
                        'VoicebandContinuity' => 'Voiceband Continuity',
                        'CarrierID'         => 'Continued phone number (FNN)',
                        'CentralSplitter'   => 'Central Splitter',
                        'StabilityProfile'  => 'Stability Profile',
                        'Battery'           => 'Battery',
                        'BatteryMonitor'    => 'Battery Monitor',
                        'NTDID'             => 'NTD ID',
                        'DataPortID'        => 'UNI-D Port (Data Port ID)',
                        'NBNCRD'            => 'NBN Customer Requested Date',
                        'TrafficClass1'     => 'Traffic Class 1',
                        'TrafficClass2'     => 'Traffic Class 2',
                        'AnniversaryDay'    => 'Anniversary Day',
                        'BillingProviderID' => 'Billing Provider ID',
                        'BundleReference'   => 'Bundle Reference',
                        'CPEDirectoryID'    => 'CPE Directory ID',
                        'CPEServiceID'      => 'CPE Service ID',
                        'CPEPlanID'         => 'CPE Plan',
                        'NBNCPEServiceID'   => 'NBN CPE Service ID',
                        'NBNCPEPlanID'      => 'NBN CPE Plan',
                        'AppointmentSlot'   => 'Appointment Slot',
                        'StartDateTime'     => 'Appointment Start',
                        'EndDateTime'       => 'Appointment End',
                    ];
                    // Never display credentials, whatever Vocus returns.
                    $hiddenKeys = ['Password', 'AccessKey', 'AliasKey'];
                    // Anything else Vocus returns is shown with a readable label.
                    $extra = collect($liveData)
                        ->reject(fn ($v, $k) => isset($fields[$k]) || in_array($k, $hiddenKeys, true) || stripos((string) $k, 'IPv6') !== false || is_array($v) || $v === null || $v === '')
                        ->mapWithKeys(fn ($v, $k) => [$k => trim(preg_replace('/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', ' ', (string) $k))]);
                    $fields = $fields + $extra->all();
                @endphp
                <dl class="ui-kv">
                    @foreach($fields as $key => $label)
                        @if(isset($liveData[$key]) && $liveData[$key] !== '')
                            <dt>{{ $label }}</dt>
                            <dd @class(['ui-mono' => in_array($key, $monoKeys)])>{{ $liveData[$key] }}</dd>
                        @endif
                    @endforeach
                </dl>
            @else
                {{-- Stored data (no live record yet, pending order, or Vocus unreachable) --}}
                @php
                    $stored = [
                        'Service ID' => $service->vocus_service_id, 'Status' => $service->service_status, 'Scope' => $service->service_scope,
                        'Plan' => $service->plan_id, 'Technology' => $service->service_type, 'Service Level' => $service->service_level,
                        'Order Type' => $service->order_type, 'Customer' => $service->customer_name, 'Phone' => $service->phone,
                        'Authentication Type' => $service->auth_type, 'IP Type (assignment)' => $service->ip_assignment, 'IP Address' => $service->ip_address,
                        'Customer Reference' => $service->reference, 'Central Splitter' => $service->central_splitter,
                        'PPPoE Username' => $service->username, 'Realm' => $service->realm, 'Directory ID' => $service->directory_id,
                        'NBN Instance (PRI)' => $service->nbn_instance_id, 'AVC ID' => $service->avc_id, 'CVC ID' => $service->cvc_id,
                        'Copper Pair ID' => $service->copper_pair_id, 'NTD ID' => $service->ntd_id, 'UNI-D Port' => $service->uni_port,
                        'Service Class' => $service->service_class, 'Postcode' => $service->location_reference,
                        'Last synced' => $service->synced_at?->diffForHumans(),
                    ];
                @endphp
                <dl class="ui-kv">
                    @foreach($stored as $label => $value)
                        @if($value !== null && $value !== '')
                            <dt>{{ $label }}</dt>
                            <dd>{{ $value }}</dd>
                        @endif
                    @endforeach
                </dl>
            @endif
        </x-ui.card>

        {{-- Service management panel --}}
        <div class="grid gap-4">

            {{-- Pricing snapshot taken at order time (admin only) --}}
            <x-ui.card class="ui-card--stack" title="Pricing (AUD / month)">
                @if($service->cost_price !== null || $service->sell_price !== null)
                    <dl class="ui-kv">
                        <dt>Plan</dt>
                        <dd>{{ $service->vocusPlan?->name ?? $service->plan_id }}</dd>
                        <dt>Cost</dt>
                        <dd>${{ number_format((float) $service->cost_price, 2) }}</dd>
                        <dt>Sell</dt>
                        <dd>${{ number_format((float) $service->sell_price, 2) }}</dd>
                        <dt>Margin</dt>
                        <dd><strong @class(['ui-text-danger' => (float) $service->margin < 0, 'ui-text-success' => (float) $service->margin >= 0])>${{ number_format((float) $service->margin, 2) }}</strong></dd>
                    </dl>
                @else
                    <p class="ui-muted">No price recorded (service not ordered through a configured plan).</p>
                @endif
            </x-ui.card>

            {{-- HaloPSA billing: subscription + recurring invoice line --}}
            <x-ui.card class="ui-card--stack" id="halo-billing-card" title="HaloPSA billing">
                <x-slot name="actions"><x-ui.badge :variant="$haloVariant">{{ $haloLabel }}</x-ui.badge></x-slot>
                <dl class="ui-kv">
                    <dt>Halo item</dt>
                    <dd>{{ $service->vocusPlan?->halo_item_name ?: ($service->vocusPlan?->halo_item_id ? 'Item #'.$service->vocusPlan->halo_item_id : 'Plan not linked to an item') }}</dd>
                    <dt>Agreement</dt>
                    <dd>{{ $service->halo_contract_ref ?: ($service->halo_contract_id ? 'Agreement #'.$service->halo_contract_id : '-') }}</dd>
                    <dt>Subscription</dt>
                    <dd>{{ $service->halo_subscription_id ? '#'.$service->halo_subscription_id : '-' }}</dd>
                    <dt>Recurring invoice line</dt>
                    <dd>{{ $service->halo_recurring_line_id ? '#'.$service->halo_recurring_line_id.' on invoice #'.$service->halo_recurring_invoice_id : '-' }}</dd>
                    <dt>Last synced</dt>
                    <dd>{{ $service->halo_synced_at ? $service->halo_synced_at->diffForHumans() : 'never' }}</dd>
                </dl>
                @if($service->halo_sync_error)
                    <x-ui.alert variant="danger">{{ $service->halo_sync_error }}</x-ui.alert>
                @endif
                @if($service->client_id && $service->client?->halopsa_reference && auth()->user()?->can('sync.run'))
                    <div id="halo-svc-ri-box" class="ui-card__section"
                         data-list-url="{{ route('admin.services.internet.halo.recurringInvoices', $service) }}"
                         data-save-url="{{ route('admin.services.internet.halo.recurringInvoice', $service) }}">
                        <label for="halo-svc-ri-select">Bill on this agreement / recurring invoice</label>
                        <p id="halo-svc-ri-current">
                            @if($service->halo_override_invoice_id)
                                {{ $service->halo_override_invoice_name ?: 'Recurring invoice' }} (id {{ $service->halo_override_invoice_id }})
                            @else
                                <span class="ui-muted">Automatic: found by the agreement rule in Settings → HaloPSA → Billing.</span>
                            @endif
                        </p>
                        <div class="flex flex-wrap items-center gap-2">
                            <select id="halo-svc-ri-select" class="dd-input" hidden></select>
                            <x-ui.button id="halo-svc-ri-load" size="sm">Choose</x-ui.button>
                            <x-ui.button id="halo-svc-ri-save" size="sm" hidden>Save choice</x-ui.button>
                            <x-ui.button id="halo-svc-ri-clear" size="sm" variant="secondary" :hidden="! $service->halo_override_invoice_id">Use automatic</x-ui.button>
                        </div>
                        <div id="halo-svc-ri-msg" role="status" aria-live="polite" class="ui-field-msg"></div>
                    </div>
                    <script>
                    (function () {
                        var box = document.getElementById('halo-svc-ri-box');
                        if (!box) { return; }
                        var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
                        var sel = document.getElementById('halo-svc-ri-select'), msg = document.getElementById('halo-svc-ri-msg');
                        var cur = document.getElementById('halo-svc-ri-current'), clear = document.getElementById('halo-svc-ri-clear');
                        function say(t, ok) { msg.textContent = t || ''; msg.className = 'ui-field-msg ' + (ok ? 'ui-text-success' : 'ui-text-danger'); }
                        function call(method, url, body) {
                            return fetch(url, { method: method, headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: body ? JSON.stringify(body) : undefined })
                                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok, json: j }; }); });
                        }
                        function show(j) {
                            cur.textContent = j.selected_id ? ((j.selected_name || 'Recurring invoice') + ' (id ' + j.selected_id + ')') : 'Automatic: found by the agreement rule in Settings → HaloPSA → Billing.';
                            clear.hidden = ! j.selected_id;
                        }
                        document.getElementById('halo-svc-ri-load').addEventListener('click', function () {
                            say('Loading recurring invoices from HaloPSA...', true);
                            call('GET', box.dataset.listUrl).then(function (r) {
                                if (!r.ok) { say(r.json.error || r.json.message || 'Could not load recurring invoices.'); return; }
                                sel.textContent = '';
                                var first = document.createElement('option'); first.value = '';
                                first.textContent = r.json.invoices.length ? 'Select an agreement / recurring invoice' : 'No recurring invoices found for this client';
                                sel.appendChild(first);
                                r.json.invoices.forEach(function (i) {
                                    var o = document.createElement('option'); o.value = String(i.id);
                                    o.textContent = (i.contract_ref ? i.contract_ref + ' - ' : '') + i.name + ' (id ' + i.id + ')';
                                    if (r.json.selected_id === i.id) { o.selected = true; }
                                    sel.appendChild(o);
                                });
                                sel.hidden = false; document.getElementById('halo-svc-ri-save').hidden = false;
                                say(r.json.invoices.length + ' recurring invoice(s) found.', true);
                            }).catch(function () { say('Could not reach the server.'); });
                        });
                        function save(id) {
                            call('PUT', box.dataset.saveUrl, { recurring_invoice_id: id }).then(function (r) {
                                if (!r.ok) { var e = r.json.errors ? Object.values(r.json.errors).flat()[0] : null; say(e || r.json.error || r.json.message || 'Could not save.'); return; }
                                show(r.json); say(id ? 'Saved. The service is queued for a Halo update.' : 'Back to automatic.', true);
                            }).catch(function () { say('Could not reach the server.'); });
                        }
                        document.getElementById('halo-svc-ri-save').addEventListener('click', function () {
                            if (!sel.value) { say('Pick a recurring invoice first.'); return; }
                            save(parseInt(sel.value, 10));
                        });
                        clear.addEventListener('click', function () { save(null); });
                    })();
                    </script>
                @endif
                @if(auth()->user()?->can('sync.run'))
                    <form method="POST" action="{{ route('admin.services.internet.halo-sync.one', $service) }}" class="flex flex-wrap items-center gap-2">
                        @csrf
                        <x-ui.button type="submit" size="sm" :disabled="! $service->client_id || ! $haloBilling->enabled()">Sync to Halo</x-ui.button>
                        @if(! $service->client_id)
                            <span class="ui-muted">Assign a client first.</span>
                        @elseif(! $haloBilling->enabled())
                            <span class="ui-muted">Enable billing sync in Settings → HaloPSA.</span>
                        @endif
                    </form>
                @endif
            </x-ui.card>

            <x-asset-sync-card entity="internet_service" :record="$service" />

            {{-- Client assignment --}}
            <x-ui.card class="ui-card--stack" title="Assigned Client">
                @if($service->client)
                    <p><a href="{{ route('admin.clients.edit', $service->client) }}" class="ui-link">{{ $service->client->business_name ?? $service->client->name }}</a></p>
                @else
                    <p class="ui-muted">Not assigned</p>
                @endif
                <form method="POST" action="{{ route('admin.services.internet.assignClient', $service) }}" class="flex items-center gap-2">
                    @csrf
                    <label for="assign-client" class="sr-only">Client</label>
                    <select id="assign-client" name="client_id" class="dd-input flex-1">
                        <option value="">— None —</option>
                        @foreach($clients as $client)
                            <option value="{{ $client->id }}" {{ $service->client_id == $client->id ? 'selected' : '' }}>
                                {{ $client->business_name ?? $client->name }}
                            </option>
                        @endforeach
                    </select>
                    <x-ui.button type="submit" size="sm">Save</x-ui.button>
                </form>
            </x-ui.card>

            {{-- Status actions --}}
            <x-ui.card class="ui-card--stack" title="Service Actions">
                <div class="grid gap-2">
                    @if(! $service->canChangeStatus())
                        <p class="ui-muted">Status changes are unavailable while a Vocus transaction is in progress.</p>
                    @endif
                    @if($service->canChangeStatus() && $service->supportsSuspendResume() && $service->service_status === 'ACTIVE')
                        <form method="POST" action="{{ route('admin.services.internet.setStatus', $service) }}">
                            @csrf
                            <input type="hidden" name="status" value="SUSPEND">
                            <x-ui.button type="submit" variant="secondary" block
                                    onclick="return confirm('Suspend this service? The end user will lose connectivity.');">Suspend Service</x-ui.button>
                        </form>
                    @elseif($service->canChangeStatus() && $service->supportsSuspendResume() && $service->service_status === 'SUSPEND')
                        <form method="POST" action="{{ route('admin.services.internet.setStatus', $service) }}">
                            @csrf
                            <input type="hidden" name="status" value="ACTIVE">
                            <x-ui.button type="submit" variant="secondary" block>Resume Service</x-ui.button>
                        </form>
                    @endif
                    @unless($service->supportsSuspendResume())
                        <p class="ui-muted">Suspend and Resume are only available for Layer 3 / Reseller-Connect services (not Layer 2 / NCL2).</p>
                    @endunless

                    @if($service->canChangeStatus() && $service->service_status !== 'INACTIVE')
                        <form method="POST" action="{{ route('admin.services.internet.setStatus', $service) }}">
                            @csrf
                            <input type="hidden" name="status" value="INACTIVE">
                            <x-ui.button type="submit" variant="danger" block
                                    onclick="return confirm('Cancel this service? This action cannot be undone. Vocus will deactivate the NBN connection.');">Cancel Service</x-ui.button>
                        </form>
                    @endif
                </div>
            </x-ui.card>
        </div>
    </div>

    {{-- Diagnostics --}}
    <x-ui.card class="ui-card--stack" title="Diagnostics">
        @if($service->isLayer2())
            <p class="ui-muted">The authentication log and session disconnect are only available for Reseller-Connect (Layer 3) services.</p>
        @else
            <div class="flex flex-wrap gap-2">
                <form method="POST" action="{{ route('admin.services.internet.diagnostic', $service) }}">
                    @csrf
                    <input type="hidden" name="type" value="AUTH-LOG">
                    <x-ui.button type="submit">Fetch Auth Log</x-ui.button>
                </form>
                <form method="POST" action="{{ route('admin.services.internet.diagnostic', $service) }}">
                    @csrf
                    <input type="hidden" name="type" value="DISCONNECT">
                    <x-ui.button type="submit" variant="secondary"
                            onclick="return confirm('Disconnect the current active session for this service?');">Disconnect Session</x-ui.button>
                </form>
            </div>
        @endif

        @if($diagnostics->isNotEmpty())
            <div class="grid gap-3">
            @foreach($diagnostics as $diag)
                <div class="ui-subcard">
                    <div class="flex items-center justify-between gap-2">
                        <strong>{{ $diag->diagnostic_type }}</strong>
                        <span class="ui-muted">{{ $diag->created_at->diffForHumans() }}</span>
                    </div>
                    @if($diag->diagnostic_type === 'AUTH-LOG' && !empty($diag->result['records']))
                        <x-ui.table :compact="true">
                            <thead>
                                <tr><th>DateTime</th><th>Result</th><th>Reason</th></tr>
                            </thead>
                            <tbody>
                            @foreach($diag->result['records'] as $rec)
                                <tr>
                                    <td class="ui-mono">{{ $rec['datetime'] ?? '-' }}</td>
                                    <td><x-ui.badge :variant="($rec['auth_result'] ?? '') === 'PASS' ? 'success' : 'danger'">{{ $rec['auth_result'] ?? '-' }}</x-ui.badge></td>
                                    <td>{{ $rec['reason'] ?? '-' }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </x-ui.table>
                    @elseif($diag->transaction_id)
                        <p class="ui-muted">Transaction: <code class="ui-code">{{ $diag->transaction_id }}</code></p>
                    @else
                        <p class="ui-muted">No details recorded.</p>
                    @endif
                </div>
            @endforeach
            </div>
        @else
            <p class="ui-muted">No diagnostics run yet.</p>
        @endif
    </x-ui.card>

    {{-- Notes --}}
    <x-ui.card class="ui-card--stack" title="Internal Notes">
        <p class="ui-prewrap">{{ $service->notes ?: '—' }}</p>
    </x-ui.card>
</div>

<script>
function showTxnAlert(variant, text) {
    const box = document.getElementById('txn-alert');
    if (!box) return;
    box.replaceChildren();
    const alert = document.createElement('div');
    alert.className = 'ui-alert ui-alert--' + variant;
    alert.setAttribute('role', variant === 'danger' || variant === 'warning' ? 'alert' : 'status');
    const body = document.createElement('div');
    body.className = 'ui-alert__body';
    body.textContent = text;
    alert.appendChild(body);
    box.appendChild(alert);
}

document.querySelectorAll('[data-sandbox-state]').forEach(function (b) {
    b.addEventListener('click', function () {
        b.disabled = true;
        fetch('{{ route('admin.services.internet.sandboxPoll', $service) }}', {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}', 'Accept': 'application/json', 'Content-Type': 'application/json' },
            body: JSON.stringify({ state: b.getAttribute('data-sandbox-state') }),
        })
        .then(r => r.json().catch(() => ({ error: 'Unexpected response from the server.' })))
        .then(data => { showTxnAlert(data.error ? 'danger' : 'success', data.error || data.message); })
        .catch(() => showTxnAlert('danger', 'Could not reach the server. Try again shortly.'))
        .finally(() => { b.disabled = false; });
    });
});

// Manual polling only. Account-level / unknown-transaction errors stop here and are shown
// inline (no alert() loop); a Vocus error never triggers an automatic retry.
function pollStatus() {
    const btn = document.getElementById('poll-btn');
    if (btn) btn.disabled = true;
    fetch('{{ route('admin.services.internet.poll', $service) }}', {
        method: 'POST',
        headers: {
            'X-CSRF-TOKEN': '{{ csrf_token() }}',
            'Accept': 'application/json',
        },
    })
    .then(r => r.json().catch(() => ({ error: 'Unexpected response from the server.', stop: true })))
    .then(data => {
        if (data.error) {
            showTxnAlert('danger', data.error);
            if (data.reload) { setTimeout(() => window.location.reload(), 2500); return; }
            if (btn && !data.stop) btn.disabled = false;
            if (btn && data.stop) btn.title = 'Fix the problem above, then reload the page to try again.';
            return;
        }
        const el = document.getElementById('txn-state');
        if (el) el.textContent = data.transaction_state;
        if (data.cooldown) {
            showTxnAlert('info', data.message || 'Checked recently. Try again later.');
            if (btn) btn.disabled = false;
            return;
        }
        if (['SUCCESS', 'FAILED', 'WITHDRAWN'].includes(data.transaction_state)) {
            window.location.reload();
            return;
        }
        showTxnAlert('info', 'Vocus reports the transaction as ' + data.transaction_state + '.');
        if (btn) btn.disabled = false;
    })
    .catch(() => {
        showTxnAlert('danger', 'Could not reach the server. Try again shortly.');
        if (btn) btn.disabled = false;
    });
}
</script>
@endsection
