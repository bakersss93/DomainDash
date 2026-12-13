@extends('layouts.app')

@section('content')
    @php $tenantsText = implode("\n", $ms['allowed_tenants']); @endphp
    <div class="ui-page">
        <x-ui.page-header title="Single sign-on" subtitle="Staff sign in with Microsoft Entra ID (SAML). Clients sign in with their own Microsoft work account (Sign in with Microsoft).">
            <x-slot name="actions">
                <x-ui.button :href="route('admin.sso.create')" variant="primary">
                    <x-ui.icon name="plus" :size="16" /> Staff SAML connection
                </x-ui.button>
            </x-slot>
        </x-ui.page-header>

        @if (session('status'))
            <x-ui.alert variant="success" :dismissible="true">{{ session('status') }}</x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert variant="danger" title="Please fix the following">
                <ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                <x-ui.error-help :article="\App\Support\Help\HelpHint::CLIENT_SIGN_IN" />
            </x-ui.alert>
        @endif

        <x-ui.card :flush="true" title="Staff SAML connections" description="One per Entra tenant that signs in your own team. Group to role mapping lives on each connection.">
            @if ($connections->isEmpty())
                <x-ui.empty-state title="No staff connections yet" text="Create a staff connection, paste the values into an Entra enterprise application, then enable it." />
            @else
                <x-ui.table>
                    <thead>
                    <tr><th>Name</th><th>Email domains</th><th>Users</th><th>Status</th><th style="text-align:right;">Actions</th></tr>
                    </thead>
                    <tbody>
                    @foreach ($connections as $c)
                        <tr>
                            <td><a href="{{ route('admin.sso.edit', $c) }}">{{ $c->name }}</a></td>
                            <td style="white-space:normal;">{{ $c->domains->pluck('domain')->implode(', ') ?: '-' }}</td>
                            <td>{{ $c->users_count }}</td>
                            <td><x-ui.badge :variant="$c->enabled ? 'success' : 'neutral'">{{ $c->enabled ? 'Enabled' : 'Disabled' }}</x-ui.badge></td>
                            <td style="text-align:right;">
                                <x-ui.button :href="route('admin.sso.edit', $c)" variant="secondary" size="sm">Edit</x-ui.button>
                                @if ($c->enabled)
                                    <x-ui.button :href="$c->loginUrl()" variant="ghost" size="sm" target="_blank" rel="noopener">Test sign-in</x-ui.button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </x-ui.table>
            @endif
        </x-ui.card>

        @include('admin.sso.partials.https-warning')

        <x-ui.setup-steps :open="($ms['client_id'] ?? '') === ''">
            <li>In the <strong>Entra admin centre of your own tenant</strong> open <strong>App registrations &gt; New registration</strong>. Name it (clients see this name on the Microsoft sign-in screen).</li>
            <li><strong>Supported account types</strong>: <strong>Multiple Entra ID tenants</strong> with <strong>Allow all tenants</strong>. Do not choose personal Microsoft accounts. (<em>Allow only certain tenants (Preview)</em> also works, but every client tenant must then be added to that list.)</li>
            <li><strong>Redirect URI</strong>: platform <strong>Web</strong>, pasted from the Redirect URI field below. It must match exactly.</li>
            <li><strong>Authentication</strong>: leave the implicit-grant boxes (<strong>Access tokens</strong> and <strong>ID tokens</strong>) unticked. This platform uses the authorization-code flow with a client secret and receives the ID token from Microsoft's token endpoint.</li>
            <li><strong>Certificates &amp; secrets &gt; New client secret.</strong> Copy the secret <strong>Value</strong> (not the Secret ID) straight away into <strong>Client secret</strong>, and set a reminder before it expires.</li>
            <li><strong>API permissions &gt; Microsoft Graph &gt; Delegated permissions</strong>: <code class="ui-code">openid</code>, <code class="ui-code">profile</code>, <code class="ui-code">email</code> and <code class="ui-code">User.Read</code>.</li>
            <li>Optional, for <strong>Trust Microsoft sign-in for MFA</strong>: <strong>Token configuration &gt; Add optional claim &gt; ID</strong> token, add <code class="ui-code">amr</code>.</li>
            <li>Copy the <strong>Application (client) ID</strong> from <strong>Overview</strong> into the field below, tick <strong>Enable Sign in with Microsoft for clients</strong> and save. Then switch on <strong>Enable Microsoft sign-in</strong> for each client user.</li>
        </x-ui.setup-steps>

        <form method="POST" action="{{ route('admin.sso.microsoft') }}">
            @csrf
            <x-ui.card title="Sign in with Microsoft (clients)" description="One multi-tenant Entra app registration in your own tenant. Clients are never created automatically: you add each client user first, then they can link their Microsoft work account.">
                <x-slot name="actions"><x-ui.help-link article="security/client-microsoft-sign-in" size="sm" /></x-slot>
                <x-ui.copy-field id="sso-ms-redirect" label="Redirect URI (paste into the Entra app registration, platform Web)" :value="$msRedirectUri" hint="Derived from APP_URL (https once HTTPS is set up). It must match exactly." />
                <div class="ui-field" style="margin:1rem 0;">
                    <x-ui.permission-list heading="Required Microsoft Graph API permissions" type="Delegated" :items="['openid', 'profile', 'email', 'User.Read']" note="Optional, for Trust Microsoft sign-in for MFA: add the amr optional claim to the ID token." />
                </div>
                <div class="ui-field">
                    <input type="hidden" name="enabled" value="0">
                    <label class="flex items-center gap-2"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $ms['enabled']))> Enable Sign in with Microsoft for clients</label>
                </div>
                <x-ui.field label="Application (client) ID" name="client_id" :value="old('client_id', $ms['client_id'])" placeholder="00000000-0000-0000-0000-000000000000" />
                <x-ui.field label="Client secret" name="client_secret" type="password" value="" autocomplete="new-password"
                            :placeholder="$ms['client_secret'] !== '' ? 'Stored. Leave blank to keep it.' : ''"
                            help="Create it under Certificates and secrets in the app registration. Stored encrypted; it is never shown again." />
                <x-ui.field label="Allowed Microsoft tenant IDs (optional)" name="allowed_tenants" as="textarea" rows="3" :value="old('allowed_tenants', $tenantsText)"
                            help="One tenant ID per line. Leave empty to accept any organisation (a user must still already exist in DomainDash). You can also lock a single client to one tenant on the client's edit page." />
                <div class="ui-field">
                    <input type="hidden" name="require_client_tenant" value="0">
                    <label class="flex items-start gap-2"><input type="checkbox" name="require_client_tenant" value="1" @checked(old('require_client_tenant', $ms['require_client_tenant']))>
                        <span>Require a tenant ID for each client before its users can sign in with Microsoft<small class="ui-help" style="display:block">On (recommended): a user can only sign in, or link their Microsoft account for the first time, when every client they belong to has its Microsoft tenant ID set on the client's edit page. The allowed tenants list above does not replace this.</small></span></label>
                    @unless (old('require_client_tenant', $ms['require_client_tenant']))
                        <p class="ui-help" role="alert"><strong>Warning:</strong> with this off, anyone who controls ANY Microsoft tenant and holds a sign-in name matching a client user's email can claim that account on first sign-in. Only turn it off if you accept that risk.</p>
                    @endunless
                </div>
                <div class="ui-field">
                    <input type="hidden" name="trust_mfa_clients" value="0">
                    <label class="flex items-start gap-2"><input type="checkbox" name="trust_mfa_clients" value="1" @checked(old('trust_mfa_clients', $ms['trust_mfa_clients']))>
                        <span>Trust Microsoft sign-in for MFA (clients)<small class="ui-help" style="display:block">Off (default): DomainDash's own MFA is still required. On: DomainDash's MFA is skipped only when the Microsoft ID token itself contains the <code>mfa</code> authentication method (<code>amr</code> claim). Microsoft only sends <code>amr</code> in v2 ID tokens if you add it as an optional claim on the app registration, and the client's tenant controls how MFA is enforced, so leave this off unless you have verified it.</small></span></label>
                    @if (old('trust_mfa_clients', $ms['trust_mfa_clients']))
                        <p class="ui-help" role="alert"><strong>Warning:</strong> MFA is delegated to each client's own Microsoft tenant policy. Users whose sign-in has no <code>mfa</code> claim still get DomainDash's MFA.</p>
                    @endif
                </div>
                <x-slot name="footer">
                    <span class="ui-card__hint">Needs delegated permissions openid, profile, email and User.Read.</span>
                    <x-ui.button type="submit" variant="primary">Save Microsoft sign-in</x-ui.button>
                </x-slot>
            </x-ui.card>
        </form>

        <form method="POST" action="{{ route('admin.sso.reauth') }}">
            @csrf
            <x-ui.card title="Require Microsoft sign-in again" description="How long a Microsoft sign-in stays valid in DomainDash. After this many hours the person is signed out and must sign in with Microsoft again, and Microsoft is asked to prompt for credentials instead of silently reusing its browser session. 0 means never (the old behaviour).">
                <x-slot name="actions"><x-ui.help-link article="security/staff-sso-saml" size="sm" /></x-slot>
                <x-ui.field label="Staff (hours)" name="staff_reauth_hours" type="number" min="0" max="8760" :value="old('staff_reauth_hours', $reauth['staff_hours'])" help="Default 12. Applies to staff Microsoft Entra (SAML) sign-ins. A connection's Always ask for Microsoft sign-in still overrides this." />
                <x-ui.field label="Clients (hours)" name="client_reauth_hours" type="number" min="0" max="8760" :value="old('client_reauth_hours', $reauth['client_hours'])" help="Default 24. Applies to client Sign in with Microsoft. For the strongest result also set a sign-in frequency in Microsoft Entra Conditional Access." />
                <x-slot name="footer">
                    <span class="ui-card__hint">Based on when Microsoft last authenticated the person, not when they last used DomainDash.</span>
                    <x-ui.button type="submit" variant="primary">Save</x-ui.button>
                </x-slot>
            </x-ui.card>
        </form>

        <form method="POST" action="{{ route('admin.sso.settings') }}">
            @csrf
            <x-ui.card title="Login method policy" description="Choose how each audience may sign in. Microsoft sign-in is never blocked; this controls the password.">
                <x-slot name="actions"><x-ui.help-link article="security/client-microsoft-sign-in" size="sm" /></x-slot>
                <x-ui.field label="Staff" name="staff_login" as="select" help="Microsoft only is refused unless an enabled staff SAML connection exists and an active Administrator keeps the password exception.">
                    <option value="both" @selected(old('staff_login', $policy['staff_login']) === 'both')>Password and Microsoft</option>
                    <option value="microsoft_only" @selected(old('staff_login', $policy['staff_login']) === 'microsoft_only')>Microsoft only</option>
                </x-ui.field>
                <x-ui.field label="Clients" name="client_login" as="select" help="Microsoft only is refused unless Sign in with Microsoft is configured above. A client can override this on its own edit page.">
                    <option value="both" @selected(old('client_login', $policy['client_login']) === 'both')>Password and Microsoft</option>
                    <option value="microsoft_only" @selected(old('client_login', $policy['client_login']) === 'microsoft_only')>Microsoft only</option>
                </x-ui.field>
                <fieldset class="ui-field">
                    <legend class="ui-label">Users who may also use a password (exception)</legend>
                    @forelse ($passwordUsers as $u)
                        <p><a href="{{ route('admin.users.edit', $u) }}">{{ $u->name }} &lt;{{ $u->email }}&gt;</a>@unless ($u->is_active) <small>(disabled)</small>@endunless</p>
                    @empty
                        <p class="ui-help">Nobody yet.</p>
                    @endforelse
                    <p class="ui-help">Set the exception on a user's edit page (administrators only). Keep at least one Administrator here as a break-glass login, with its password and authenticator stored safely, and test it before closing password sign-in.</p>
                </fieldset>
                <x-slot name="footer">
                    <span class="ui-card__hint">Refused if it could lock everyone out.</span>
                    <x-ui.button type="submit" variant="primary">Save policy</x-ui.button>
                </x-slot>
            </x-ui.card>
        </form>
    </div>
@endsection
