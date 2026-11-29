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
    <x-ui.alert variant="danger" title="Microsoft 365 licensing">{{ session('partner_error') }} <x-ui.error-help /></x-ui.alert>
@endif

<div class="dd-set-actions" style="justify-content:flex-start;margin-bottom:12px;">
    <x-ui.help-link article="integrations/microsoft-365-licensing" variant="primary" />
</div>

<x-ui.setup-steps :open="! $auth['authorised']">
    <li>In the <strong>Entra admin centre of your own (partner) tenant</strong> open <strong>App registrations</strong> and select the app used for the Connection tab. Licensing reuses it and only adds delegated permissions. It is read-only: nothing here can change a licence.</li>
    <li><strong>Authentication</strong>: set <strong>Supported account types</strong> to <strong>Multiple Entra ID tenants</strong> and <strong>Allow all tenants</strong> (customer tenants cannot use a single-tenant app).</li>
    <li><strong>Authentication &gt; Add a platform &gt; Web</strong>: add the <strong>Redirect URI</strong> from the card below. It must match exactly, and Microsoft only accepts https.</li>
    <li><strong>API permissions &gt; Add a permission &gt; Microsoft Graph &gt; Delegated permissions</strong>: add the five permissions listed below, then select <strong>Grant admin consent</strong> for your own tenant.</li>
    <li><strong>GDAP</strong>: the account you authorise with must be in the security group that holds <strong>Global Reader</strong> for your customers' GDAP relationships.</li>
    <li>Save the Connection tab, then select <strong>Authorise</strong> below and sign in with that partner account (it must complete MFA).</li>
    <li>For each customer tenant select <strong>Grant consent</strong> (card "Consent per customer tenant"). It needs the <strong>Cloud Application Administrator</strong> or <strong>Application Administrator</strong> role in that customer's GDAP relationship, or the customer's own administrator.</li>
</x-ui.setup-steps>

@include('admin.sso.partials.https-warning')

<x-ui.card title="Values for Microsoft Entra" description="Enter these in the same app registration. Licensing needs delegated Microsoft Graph permissions, never ReadWrite.">
    <div style="display:grid;gap:1rem;">
        <div class="ui-field">
            <span class="ui-label">Supported account types</span>
            <p class="ui-help" style="margin:0;"><strong>Multiple Entra ID tenants</strong> and <strong>Allow all tenants</strong>. <em>Allow only certain tenants (Preview)</em> also works, but every client tenant must then be added to that list or its licences stop syncing.</p>
        </div>
        <x-ui.copy-field id="m365-redirect" label="Redirect URI (platform: Web)" :value="$redirectUri" hint="Authentication > Add a platform > Web. Built from the platform address; it must match exactly." />
        <div class="ui-field">
            <span class="ui-label">Delegated permissions (Microsoft Graph)</span>
            <p class="ui-help" style="margin:0 0 .5rem;">API permissions > Add a permission > Microsoft Graph > <strong>Delegated permissions</strong>, then <strong>Grant admin consent</strong>.</p>
            <div style="display:grid;gap:.75rem;">
                @foreach (['LicenseAssignment.Read.All', 'User.Read.All', 'offline_access', 'openid', 'profile'] as $i => $perm)
                    <x-ui.copy-field :id="'m365-perm-'.$i" :label="$perm" :value="$perm" />
                @endforeach
            </div>
        </div>
        <div class="ui-field">
            <span class="ui-label">GDAP role</span>
            <p class="ui-help" style="margin:0;"><strong>Global Reader</strong>, assigned to the security group of the account you authorise with, in each customer's GDAP relationship.</p>
        </div>
        <div class="ui-field">
            <span class="ui-label">Per-customer consent</span>
            <p class="ui-help" style="margin:0;">Needs <strong>Cloud Application Administrator</strong> or <strong>Application Administrator</strong> in that customer's GDAP relationship, or the customer's own administrator.</p>
        </div>
    </div>
</x-ui.card>

<x-ui.card title="Authorise" description="A partner administrator signs in once. DomainDash stores the refresh token encrypted and uses it to read each customer tenant.">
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

<x-ui.card title="Consent per customer tenant" description="Each customer tenant must consent to the app once. Consent needs the Cloud Application Administrator or Application Administrator role in that customer's GDAP relationship, or the customer's own administrator. Consent is shown as Missing when Microsoft answers a consent error (AADSTS65001) during a sync.">
    <div class="dd-set-actions" style="justify-content:flex-start;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
        <form method="POST" action="{{ route('admin.m365.sync') }}">@csrf<input type="hidden" name="return" value="settings">
            <x-ui.button type="submit" variant="secondary" :disabled="! $auth['authorised']">Sync all now</x-ui.button>
        </form>
        <span class="dd-set-help">
            @if ($lastRun) Last full sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}@if ($lastRun->error) &mdash; {{ \App\Support\Help\HelpHint::strip($lastRun->error) }} @if ($lastRun->status !== 'ok')<x-ui.error-help :article="\App\Support\Help\HelpHint::LICENSING" />@endif @endif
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
                            @if ($st?->last_error_reason) <span style="font-size:12px;">{{ \App\Support\Help\HelpHint::strip($st->last_error) }}</span> <x-ui.error-help :article="\App\Support\Help\HelpHint::LICENSING" />
                            @elseif ($st?->last_success_at) {{ $st->last_success_at->diffForHumans() }}
                            @else <span class="dd-set-help">Never</span> @endif
                        </td>
                        <td>
                            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                                <form method="POST" action="{{ route('admin.partner.consent', $c) }}"
                                      onsubmit="return confirm('This opens Microsoft to grant tenant-wide admin consent for {{ e(addslashes($c->business_name)) }}. Sign in with an account that has the Cloud Application Administrator or Application Administrator role for this customer. Continue?');">@csrf
                                    <x-ui.button type="submit" size="sm" variant="secondary" :disabled="! $configured">Grant consent</x-ui.button>
                                </form>
                                <form method="POST" action="{{ route('admin.m365.sync.client', $c) }}">@csrf<input type="hidden" name="return" value="settings">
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
