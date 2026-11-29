@php
    $p = \App\Services\Microsoft\Partner\PartnerSettings::all();
    $configured = \App\Services\Microsoft\Partner\PartnerSettings::configured();
    $lastRun = \App\Models\SyncRun::query()->where('provider', \App\Jobs\SyncPartnerTenantsJob::PROVIDER)->where('scope', \App\Jobs\SyncPartnerTenantsJob::SCOPE)->latest('id')->first();
    $sources = [
        \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_DELEGATED => 'Delegated admin customers (least privilege: DelegatedAdminRelationship.Read.All)',
        \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_CONTRACTS => "Contracts (Directory.Read.All, also returns each customer's default domain)",
        \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_BOTH => 'Both, merged (needs both permissions)',
    ];
@endphp
@if (session('partner_error'))
    <x-ui.alert variant="danger" title="Microsoft Partner">{{ session('partner_error') }} <x-ui.error-help /></x-ui.alert>
@endif

<div class="dd-set-actions" style="justify-content:flex-start;margin-bottom:12px;">
    <x-ui.help-link article="integrations/microsoft-partner-connection" variant="primary" />
</div>

<x-ui.setup-steps :open="! $configured">
    <li>In the <strong>Microsoft Entra admin centre of your own (partner) tenant</strong> open <strong>App registrations &gt; New registration</strong>.</li>
    <li>Name it (for example <code class="ui-code">{{ config('app.name') }} partner sync</code>). Set <strong>Supported account types</strong> to <strong>Multiple Entra ID tenants</strong> and <strong>Allow all tenants</strong>. Leave the redirect URI empty here; the Licensing tab shows the one to add.</li>
    <li>On the app's <strong>Overview</strong> page copy the <strong>Directory (tenant) ID</strong> into <strong>Partner tenant ID</strong> and the <strong>Application (client) ID</strong> into <strong>Application (client) ID</strong>, below.</li>
    <li><strong>Certificates &amp; secrets &gt; New client secret.</strong> Copy the secret <strong>Value</strong> (not the Secret ID) straight away into <strong>Client secret</strong>. Microsoft shows it once. Note the expiry date and replace the secret before then, or syncs stop.</li>
    <li><strong>API permissions &gt; Add a permission &gt; Microsoft Graph &gt; Application permissions.</strong> Add the permission(s) in <em>Values for Microsoft Entra</em> for the customer list source you choose.</li>
    <li>Select <strong>Grant admin consent</strong> for your tenant (a Global Administrator must do this, otherwise Microsoft answers 403).</li>
    <li>Pick the <strong>Customer list source</strong> below, select <strong>Save connection</strong>, then <strong>Test connection</strong> and <strong>Sync now</strong>.</li>
</x-ui.setup-steps>

<x-ui.card title="Values for Microsoft Entra" description="Enter these in the app registration in your partner tenant. Both are Microsoft Graph application permissions (not delegated), and read-only.">
    <div style="display:grid;gap:1rem;">
        <div class="ui-field">
            <span class="ui-label">App registration type</span>
            <p class="ui-help" style="margin:0;">Supported account types: <strong>Multiple Entra ID tenants</strong> and <strong>Allow all tenants</strong>. (<em>Allow only certain tenants (Preview)</em> also works for this connection, but every customer tenant used for licensing must then be added to its list.)</p>
        </div>
        <x-ui.copy-field id="partner-v-perm-delegated" label="Application permission (all sources)" value="DelegatedAdminRelationship.Read.All" hint="Microsoft Graph > Application permissions. Lists your GDAP customers. Narrow and read-only." />
        <div data-partner-sources="{{ \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_CONTRACTS }} {{ \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_BOTH }}" @if (! in_array($p['source'], [\App\Services\Microsoft\Partner\PartnerSettings::SOURCE_CONTRACTS, \App\Services\Microsoft\Partner\PartnerSettings::SOURCE_BOTH], true)) hidden @endif>
            <x-ui.copy-field id="partner-v-perm-contracts" label="Application permission (Contracts or Both only)" value="Directory.Read.All" hint="A broad directory permission. Only needed to read each customer's default domain through the legacy Contracts list." />
        </div>
        <p class="ui-help" style="margin:0;"><strong>Grant admin consent</strong> on the API permissions page after adding them.</p>
    </div>
</x-ui.card>
<script>
(function () {
    var select = document.querySelector('select[name="source"]');
    var rows = document.querySelectorAll('[data-partner-sources]');
    if (!select) { return; }
    function sync() { rows.forEach(function (r) { r.hidden = r.getAttribute('data-partner-sources').split(' ').indexOf(select.value) === -1; }); }
    select.addEventListener('change', sync);
})();
</script>

<form method="POST" action="{{ route('admin.partner.update') }}">
    @csrf
    <x-ui.card title="Microsoft partner connection" description="An app registration in your own (the partner's) Microsoft Entra tenant, used with a client secret to read your list of customer tenants. Read-only.">
        <div class="dd-set-form">
            <x-settings.input label="Partner tenant ID" name="partner_tenant_id" :value="$p['partner_tenant_id']" placeholder="00000000-0000-0000-0000-000000000000" autocomplete="off" />
            <x-settings.input label="Application (client) ID" name="client_id" :value="$p['client_id']" placeholder="00000000-0000-0000-0000-000000000000" autocomplete="off" />
            <x-settings.input label="Client secret" name="client_secret" :value="$p['client_secret']" :secret="true" placeholder="Set or update the secret VALUE" help="Stored encrypted and never shown again. Leave as is to keep the stored secret." />
            <x-settings.select label="Customer list source" name="source" :options="$sources" :value="$p['source']" :wide="true" help="Which Microsoft Graph endpoint lists your customers. The permission must be granted to the app with admin consent." />
        </div>
        <x-slot name="footer">
            <div class="dd-set-actions">
                <x-ui.button type="submit">Save connection</x-ui.button>
            </div>
        </x-slot>
    </x-ui.card>
</form>

<x-ui.card title="Test and sync" description="Test checks the secret and permission. Sync now reads your customer tenants into the Customer tenants tab.">
    <div class="dd-set-actions" style="justify-content:flex-start;flex-wrap:wrap;gap:8px;">
        <form method="POST" action="{{ route('admin.partner.test') }}">@csrf
            <x-ui.button type="submit" variant="secondary" :disabled="! $configured">Test connection</x-ui.button>
        </form>
        <form method="POST" action="{{ route('admin.partner.sync') }}">@csrf
            <x-ui.button type="submit" :disabled="! $configured">Sync now</x-ui.button>
        </form>
    </div>
    <p class="dd-set-help" style="margin-top:12px;">
        @if (! $configured)
            Save the connection first.
        @elseif ($lastRun)
            Last sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}@if ($lastRun->error) &mdash; {{ \App\Support\Help\HelpHint::strip($lastRun->error) }} @if ($lastRun->status !== 'ok')<x-ui.error-help :article="\App\Support\Help\HelpHint::PARTNER" />@endif @endif
        @else
            No sync has run yet.
        @endif
        A recurring sync can be enabled under Sync scheduler.
    </p>
</x-ui.card>
