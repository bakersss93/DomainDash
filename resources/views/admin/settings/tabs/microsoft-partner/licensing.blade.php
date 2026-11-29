@php
    use App\Services\Microsoft\Licensing\LicensingAuth;
    use App\Services\Microsoft\Partner\PartnerSettings;

    $configured = PartnerSettings::configured();
    $auth = LicensingAuth::status();
    $redirectUri = LicensingAuth::redirectUri();
    $lastRun = \App\Models\SyncRun::query()->where('provider', \App\Jobs\SyncM365LicensingJob::PROVIDER)->whereNull('client_id')->latest('id')->first();
    $clients = \App\Models\Client::query()->whereNotNull('microsoft_tenant_id')->where('microsoft_tenant_id', '!=', '')->with('m365State')->orderBy('business_name')->get(['id', 'business_name', 'microsoft_tenant_id']);
@endphp
@if (session('partner_error'))
    <x-ui.alert variant="danger" title="Microsoft 365 licensing">{{ session('partner_error') }}</x-ui.alert>
@endif
@include('admin.sso.partials.https-warning')

<x-ui.card title="1. App registration (multi-tenant, delegated permissions)" description="Licensing uses the same app registration as the connection, with extra delegated permissions. Read-only: nothing here can change a licence. Full steps: Support > Help > Integrations > Microsoft 365 licensing.">
    <ol class="dd-set-help" style="padding-left:1.2rem;line-height:1.7;">
        <li>Entra admin centre of YOUR partner tenant &gt; App registrations &gt; the app &gt; Authentication: set <strong>Supported account types</strong> to "Accounts in any organizational directory (multitenant)".</li>
        <li>Authentication &gt; Add a platform &gt; Web &gt; add this <strong>Redirect URI</strong>:
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin:6px 0;">
                <code id="m365-redirect" style="user-select:all;word-break:break-all;">{{ $redirectUri }}</code>
                <x-ui.button size="sm" variant="secondary" id="m365-copy" aria-label="Copy the redirect URI">Copy</x-ui.button>
            </div>
        </li>
        <li>API permissions &gt; Add a permission &gt; Microsoft Graph &gt; <strong>Delegated permissions</strong>: <code>LicenseAssignment.Read.All</code>, <code>User.Read.All</code>, <code>offline_access</code>, <code>openid</code>, <code>profile</code>. Then "Grant admin consent" for the partner tenant.</li>
        <li>The account you authorise with must be in the GDAP security group that holds <strong>Global Reader</strong> for your customers.</li>
    </ol>
</x-ui.card>

<x-ui.card title="2. Authorise" description="A partner administrator signs in once. DomainDash stores the refresh token encrypted and uses it to read each customer tenant.">
    @if ($auth['authorised'])
        <p><x-ui.badge variant="success">Authorised</x-ui.badge>
            Authorised as <strong>{{ $auth['name'] ?: $auth['upn'] }}</strong>@if ($auth['name'] && $auth['upn']) ({{ $auth['upn'] }})@endif
            on {{ $auth['authorised_at']?->format('Y-m-d H:i') ?? 'an unknown date' }} UTC.
            @if ($auth['rotated_at']) <span class="dd-set-help">Token last rotated {{ $auth['rotated_at']->diffForHumans() }}.</span>@endif
        </p>
    @else
        <p><x-ui.badge variant="warning">Not authorised</x-ui.badge> {{ $configured ? 'Click Authorise and sign in with a partner administrator account.' : 'Save the connection (tenant ID, application ID, secret) first.' }}</p>
    @endif
    <div class="dd-set-actions" style="justify-content:flex-start;gap:8px;flex-wrap:wrap;margin-top:12px;">
        <form method="POST" action="{{ route('admin.partner.authorise') }}">@csrf
            <x-ui.button type="submit" :disabled="! $configured">{{ $auth['authorised'] ? 'Re-authorise' : 'Authorise' }}</x-ui.button>
        </form>
        @if ($auth['authorised'])
            <form method="POST" action="{{ route('admin.partner.disconnect') }}" onsubmit="return confirm('Disconnect? The stored refresh token is deleted and licence syncs stop until you authorise again.');">@csrf
                <x-ui.button type="submit" variant="danger">Disconnect</x-ui.button>
            </form>
        @endif
    </div>
    <p class="dd-set-help" style="margin-top:12px;">Save the connection before authorising. Sign in with a partner account that completes MFA, because Microsoft requires it for access to customer tenants.</p>
</x-ui.card>

<x-ui.card title="3. Consent per customer tenant" description="Each customer tenant must consent to the app once. Consent needs the Cloud Application Administrator or Application Administrator role in that customer's GDAP relationship, or the customer's own administrator. Consent is shown as Missing when Microsoft answers a consent error (AADSTS65001) during a sync.">
    <div class="dd-set-actions" style="justify-content:flex-start;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
        <form method="POST" action="{{ route('admin.m365.sync') }}">@csrf
            <x-ui.button type="submit" variant="secondary" :disabled="! $auth['authorised']">Sync all now</x-ui.button>
        </form>
        <span class="dd-set-help">
            @if ($lastRun) Last full sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}@if ($lastRun->error) &mdash; {{ $lastRun->error }}@endif
            @else No sync has run yet. @endif
            Enable a recurring sync under Sync scheduler.
        </span>
    </div>
    @if ($clients->isEmpty())
        <x-ui.empty-state title="No client has a Microsoft tenant mapped" text="Map tenants in the Customer tenants tab first." />
    @else
        <x-ui.table>
            <thead><tr><th>Client</th><th>Tenant</th><th>Consent</th><th>Last sync</th><th>Action</th></tr></thead>
            <tbody>
                @foreach ($clients as $c)
                    @php $st = $c->m365State; @endphp
                    <tr>
                        <td><a href="{{ route('admin.m365.show', $c) }}">{{ $c->business_name }}</a></td>
                        <td style="font-family:monospace;font-size:12px;">{{ $c->microsoft_tenant_id }}</td>
                        <td>
                            @if ($st?->consent_status === 'granted') <x-ui.badge variant="success">Granted</x-ui.badge>
                            @elseif ($st?->consent_status === 'missing') <x-ui.badge variant="danger">Missing</x-ui.badge>
                            @else <x-ui.badge variant="neutral">Unknown</x-ui.badge> @endif
                        </td>
                        <td>
                            @if ($st?->last_error_reason) <span style="font-size:12px;">{{ $st->last_error }}</span>
                            @elseif ($st?->last_success_at) {{ $st->last_success_at->diffForHumans() }}
                            @else <span class="dd-set-help">Never</span> @endif
                        </td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <form method="POST" action="{{ route('admin.partner.consent', $c) }}"
                                      onsubmit="return confirm('This opens Microsoft to grant tenant-wide admin consent for {{ e(addslashes($c->business_name)) }}. Sign in with an account that has the Cloud Application Administrator or Application Administrator role for this customer. Continue?');">@csrf
                                    <x-ui.button type="submit" size="sm" variant="secondary" :disabled="! $configured">Grant consent</x-ui.button>
                                </form>
                                <form method="POST" action="{{ route('admin.m365.sync.client', $c) }}">@csrf
                                    <x-ui.button type="submit" size="sm" :disabled="! $auth['authorised']">Sync now</x-ui.button>
                                </form>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-ui.table>
    @endif
</x-ui.card>
<script>
document.getElementById('m365-copy')?.addEventListener('click', function () {
    var t = document.getElementById('m365-redirect').textContent.trim(), b = this;
    (navigator.clipboard ? navigator.clipboard.writeText(t) : Promise.reject()).then(function () { b.textContent = 'Copied'; }, function () {
        var r = document.createRange(); r.selectNode(document.getElementById('m365-redirect')); getSelection().removeAllRanges(); getSelection().addRange(r); b.textContent = 'Press Ctrl+C';
    });
});
</script>
