@extends('layouts.app')

@section('content')
    @php
        $c = $connection;
        $v = fn ($f, $d = null) => old($f, $c->$f ?? $d);
        // The connection ID is final from the moment the form is shown (pre-generated on create).
        $uuid = $c->exists ? $c->uuid : $pendingUuid;
        $entraValues = [
            ['id' => 'sso-v-entity', 'label' => 'Identifier (Entity ID)', 'value' => \App\Models\SamlConnection::spEntityIdFor($uuid), 'hint' => 'Required. Paste into Basic SAML Configuration > Identifier (Entity ID).'],
            ['id' => 'sso-v-acs', 'label' => 'Reply URL (Assertion Consumer Service URL)', 'value' => \App\Models\SamlConnection::acsUrlFor($uuid), 'hint' => 'Required. Paste into Reply URL (Assertion Consumer Service URL).'],
            ['id' => 'sso-v-login', 'label' => 'Sign on URL (Optional)', 'value' => \App\Models\SamlConnection::loginUrlFor($uuid), 'hint' => 'Recommended. Entra uses it for the app tile and for IdP-initiated starts; DomainDash only accepts sign-ins that began here.'],
        ];
        $certs = [
            'idp_x509_cert' => \App\Services\Saml\CertificateInfo::describe($v('idp_x509_cert')),
            'idp_x509_cert_2' => \App\Services\Saml\CertificateInfo::describe($v('idp_x509_cert_2')),
        ];
    @endphp
    <style>
        .sso-copy { display: flex; gap: .5rem; align-items: stretch; }
        .sso-copy input { flex: 1 1 auto; min-width: 0; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-sm); }
        .sso-copy .ui-btn { flex: 0 0 auto; min-width: 5.5rem; justify-content: center; }
        .sso-steps { list-style: decimal outside; margin: 0; padding-left: 1.25rem; display: grid; gap: .375rem; font-size: var(--dd-text-sm); color: var(--dd-text); }
        .sso-steps li::marker { color: var(--dd-accent-text); font-weight: 600; }
        .sso-details > summary { cursor: pointer; font-weight: 600; font-size: var(--dd-text-sm); }
        .sso-grid { display: grid; gap: 1rem; grid-template-columns: 1fr; }
        .sso-or { display: flex; align-items: center; gap: .75rem; margin: 1rem 0; color: var(--dd-text-soft); font-size: var(--dd-text-xs); text-transform: uppercase; letter-spacing: .05em; }
        .sso-or::before, .sso-or::after { content: ""; flex: 1; height: 1px; background: var(--dd-border); }
        .sso-na { display: grid; gap: .25rem; padding: .625rem .75rem; border: 1px dashed var(--dd-border-strong); border-radius: var(--dd-radius); background: var(--dd-surface-soft); font-size: var(--dd-text-sm); }
        .sso-cert { margin-top: .75rem; padding: .875rem 1rem; border: 1px solid var(--dd-border); border-radius: var(--dd-radius); background: var(--dd-surface-soft); }
        .sso-cert__head { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; justify-content: space-between; margin-bottom: .5rem; }
        .sso-cert__warn { margin: 0 0 .5rem; font-size: var(--dd-text-sm); font-weight: 500; color: var(--dd-warning); }
        .sso-cert dl { margin: 0; display: grid; grid-template-columns: max-content 1fr; gap: .25rem 1rem; font-size: var(--dd-text-sm); }
        .sso-cert dt { color: var(--dd-text-soft); }
        .sso-cert dd { margin: 0; min-width: 0; overflow-wrap: anywhere; }
        .sso-mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-xs); }
        .sso-attempt { padding: .75rem 0; border-top: 1px solid var(--dd-border); display: grid; gap: .375rem; font-size: var(--dd-text-sm); }
        .sso-attempt:first-child { border-top: 0; padding-top: 0; }
        .sso-attempt__head { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
        .sso-attempt__meta { color: var(--dd-text-soft); font-size: var(--dd-text-xs); overflow-wrap: anywhere; }
        .sso-groups { display: flex; flex-wrap: wrap; gap: .375rem; }
        .sso-group { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: var(--dd-text-xs); padding: .125rem .5rem; border-radius: 999px; border: 1px solid var(--dd-border-strong); overflow-wrap: anywhere; }
        .sso-group--match { border-color: var(--dd-success); color: var(--dd-success); font-weight: 600; }
        .sso-file { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; margin-bottom: .5rem; }
        .sso-file input[type=file] { font-size: var(--dd-text-sm); max-width: 100%; color: var(--dd-text-soft); }
        @media (max-width: 560px) {
            .sso-copy { flex-direction: column; }
            .sso-copy .ui-btn { width: 100%; }
            .sso-cert dl { grid-template-columns: 1fr; gap: 0; }
            .sso-cert dd { margin-bottom: .5rem; }
        }
    </style>
    <div class="ui-page" style="max-width: 980px;">
        <x-ui.page-header :title="$c->exists ? 'Edit staff SSO connection' : 'New staff SSO connection'"
                          subtitle="Microsoft Entra ID (SAML 2.0) for your own staff. Copy the values from the first card into the Entra enterprise application, then bring the Entra values back here.">
            <x-slot name="actions">
                <x-ui.button :href="route('help.show', ['security', 'staff-sso-saml'])" variant="primary" target="_blank" rel="noopener">Setup guide</x-ui.button>
                <x-ui.button :href="route('admin.sso.index')" variant="secondary">Back</x-ui.button>
            </x-slot>
        </x-ui.page-header>

        @if (session('status'))
            <x-ui.alert variant="success" :dismissible="true">{{ session('status') }}</x-ui.alert>
        @endif
        @if (session('sso_check_problems'))
            <x-ui.alert variant="warning" title="Configuration check found problems">
                <ul class="list-disc pl-5">@foreach ((array) session('sso_check_problems') as $p)<li>{{ $p }}</li>@endforeach</ul>
            </x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert variant="danger" title="Please fix the following">
                <ul class="list-disc pl-5">@foreach ($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
            </x-ui.alert>
        @endif

        <x-ui.card title="Steps in Microsoft Entra">
            <details class="sso-details" @if (! $c->exists) open @endif>
                <summary>Show the checklist</summary>
                <ol class="sso-steps" style="margin-top: .75rem;">
                    <li>In Entra open <strong>Enterprise applications &gt; New application &gt; Create your own application</strong>.</li>
                    <li>Choose <strong>Integrate any other application you don't find in the gallery (Non-gallery)</strong>.</li>
                    <li>Open <strong>Single sign-on &gt; SAML</strong>.</li>
                    <li><strong>Basic SAML Configuration</strong>: paste the values from the card below.</li>
                    <li><strong>Attributes &amp; Claims</strong>: add a group claim (<strong>Security groups</strong>, source attribute <strong>Group ID</strong>) and make sure the email, objectidentifier and tenantid claims are present (Entra sends objectidentifier and tenantid by default; email needs <code class="ui-code">user.mail</code>, or change it to <code class="ui-code">user.userprincipalname</code> if users have no mailbox).</li>
                    <li><strong>SAML Certificates</strong>: copy the <strong>App Federation Metadata Url</strong> and paste it in the second card.</li>
                    <li><strong>Users and groups</strong>: assign the security groups that should be allowed to sign in.</li>
                </ol>
            </details>
        </x-ui.card>

        @include('admin.sso.partials.https-warning')

        <x-ui.card title="Values for Microsoft Entra" description="Enterprise application > Single sign-on > Basic SAML Configuration > Edit. Copy each value into the field with the same name.">
            <div class="sso-grid">
                @foreach ($entraValues as $row)
                    <div class="ui-field">
                        <label class="ui-label" for="{{ $row['id'] }}">{{ $row['label'] }}</label>
                        <div class="sso-copy">
                            <input class="ui-input" id="{{ $row['id'] }}" type="text" readonly value="{{ $row['value'] }}" onclick="this.select()" aria-describedby="{{ $row['id'] }}-help">
                            <button type="button" class="ui-btn ui-btn--secondary" data-sso-copy="{{ $row['id'] }}">Copy</button>
                        </div>
                        <p class="ui-help" id="{{ $row['id'] }}-help">{{ $row['hint'] }}</p>
                    </div>
                @endforeach
                <div class="sso-na">
                    <strong>Relay State (Optional) — leave blank</strong>
                    <span class="ui-help">Not used. Leave this empty in Entra.</span>
                </div>
                <div class="sso-na">
                    <strong>Logout URL (Optional) — leave blank</strong>
                    <span class="ui-help">Single logout is not supported: signing out of this platform does not sign you out of Microsoft.</span>
                </div>
                <div class="ui-field">
                    <label class="ui-label" for="sso-v-metadata">Service provider metadata URL (optional, if your tool can import it)</label>
                    <div class="sso-copy">
                        <input class="ui-input" id="sso-v-metadata" type="text" readonly value="{{ \App\Models\SamlConnection::spEntityIdFor($uuid) }}" onclick="this.select()">
                        <button type="button" class="ui-btn ui-btn--secondary" data-sso-copy="sso-v-metadata">Copy</button>
                    </div>
                </div>
            </div>
            <p class="ui-help" role="status" aria-live="polite" id="sso-copy-status" style="margin-top: .75rem;"></p>
            @unless ($c->exists)
                <p class="ui-help">These URLs are final: they contain this connection's ID, which is reserved when you open this page and used when you select <strong>Create connection</strong>. They are built from the platform address ({{ rtrim(url('/'), '/') }}).</p>
            @endunless
            @if ($c->exists)
                <x-slot name="footer">
                    <form method="POST" action="{{ route('admin.sso.check', $c) }}">@csrf
                        <x-ui.button type="submit" variant="secondary">Check configuration</x-ui.button>
                    </form>
                    @if ($c->enabled)
                        <x-ui.button :href="$c->loginUrl()" variant="primary" target="_blank" rel="noopener">Test sign-in</x-ui.button>
                    @endif
                </x-slot>
            @endif
        </x-ui.card>

        <form method="POST" action="{{ $c->exists ? route('admin.sso.update', $c) : route('admin.sso.store') }}">
            @csrf
            @if ($c->exists) @method('PUT') @endif
            @unless ($c->exists)
                <input type="hidden" name="type" value="{{ $c->type }}">
                <input type="hidden" name="connection_uuid" value="{{ $uuid }}">
            @endunless

            <x-ui.card title="Values from Microsoft Entra" description="Easiest: import the App Federation Metadata URL. Or enter the values by hand from the Entra SAML Certificates and Set up sections.">
                <x-ui.field label="App Federation Metadata URL" name="metadata_url" :value="$v('metadata_url')" help="Preferred. Entra > Single sign-on > SAML Certificates > App Federation Metadata Url. Must be https." />
                <div class="ui-field">
                    <label class="flex items-center gap-2"><input type="checkbox" name="fetch_metadata" value="1" @checked(old('fetch_metadata', ! $c->exists))> Import from this URL when I save (fills the fields below, certificates included)</label>
                </div>
                <x-ui.field label="Or paste the Federation Metadata XML" name="metadata_xml" as="textarea" rows="3" value="" help="Downloaded from the same place if this server cannot reach Microsoft." />

                <div class="sso-or"><span>or enter manually</span></div>

                <x-ui.field label="Entra tenant ID (Directory ID)" name="entra_tenant_id" :value="$v('entra_tenant_id')" required
                            help="Entra > Overview > Tenant ID. Every sign-in must carry this tenant ID, so another tenant can never sign in here." />
                <x-ui.field label="Login URL (Identity Provider Single Sign-On URL)" name="idp_sso_url" :value="$v('idp_sso_url')" help="Entra > Set up > Login URL." />
                <x-ui.field label="Microsoft Entra Identifier (Identity Provider Issuer)" name="idp_entity_id" :value="$v('idp_entity_id')" help="Looks like https://sts.windows.net/{tenant-id}/" />
                <x-ui.field label="Logout URL (not used)" name="idp_slo_url" :value="$v('idp_slo_url')" help="Single logout is not supported; this is stored for reference only." />

                @foreach ([
                    'idp_x509_cert' => ['Certificate (Base64)', 'Upload the Certificate (Base64) .cer file from Entra, or paste it. The details below are read from the certificate itself.'],
                    'idp_x509_cert_2' => ['Second certificate (Base64, for rollover)', 'Add the new certificate here before Entra starts using it; remove the old one afterwards. Both are trusted for signatures.'],
                ] as $field => [$label, $help])
                    <div class="ui-field" data-sso-cert>
                        <label class="ui-label" for="field-{{ $field }}">{{ $label }}@if ($field === 'idp_x509_cert')<span class="ui-required" aria-hidden="true">*</span>@endif</label>
                        <div class="sso-file">
                            <input type="file" accept=".cer,.crt,.pem,.cert" aria-label="Upload {{ strtolower($label) }} file" data-sso-cert-file>
                            <span class="ui-help">.cer, .crt or .pem</span>
                        </div>
                        <textarea class="ui-input sso-mono" id="field-{{ $field }}" name="{{ $field }}" rows="{{ $field === 'idp_x509_cert' ? 5 : 3 }}" spellcheck="false" data-sso-cert-text>{{ $v($field) }}</textarea>
                        <p class="ui-help">{{ $help }}</p>
                        @error($field)<p class="ui-error" role="alert">{{ $message }}</p>@enderror
                        <div data-sso-cert-info aria-live="polite">@if (filled($v($field)))@include('admin.sso.partials.cert-info', ['info' => $certs[$field]])@endif</div>
                    </div>
                @endforeach

                @if ($c->exists && $c->metadata_url)
                    <x-slot name="footer">
                        <button type="submit" class="ui-btn ui-btn--secondary" form="sso-refresh">Refresh certificates from metadata URL</button>
                    </x-slot>
                @endif
            </x-ui.card>

            <x-ui.card title="Group to role mapping" description="Which Entra security groups get which role.">
                <fieldset class="ui-field">
                    <legend class="ui-label">Entra group to role mapping</legend>
                    <p class="ui-help">For each role, paste the Object ID of the Entra security group whose members get it (one per line, several groups allowed). Only staff roles are listed; the list follows the roles defined in DomainDash. Roles are re-read from the groups on every sign-in.</p>
                    @forelse ($roles as $r)
                        <div class="ui-field">
                            <label class="ui-label" for="group_map_{{ \Illuminate\Support\Str::slug($r) }}">{{ $r }}</label>
                            <textarea class="ui-input" id="group_map_{{ \Illuminate\Support\Str::slug($r) }}" name="group_map[{{ $r }}]" rows="2" placeholder="11111111-2222-3333-4444-555555555555">{{ old('group_map.'.$r, $groupsByRole[$r] ?? '') }}</textarea>
                        </div>
                    @empty
                        <p class="ui-help">No staff roles exist yet.</p>
                    @endforelse
                    @error('group_role_map')<div class="ui-error" role="alert">{{ $message }}</div>@enderror
                </fieldset>
                <x-ui.field label="Default role (when no group matches)" name="default_role" as="select" help="Leave blank to deny sign-in when no mapped group matches.">
                    <option value="">None (deny)</option>
                    @foreach ($roles as $r)
                        <option value="{{ $r }}" @selected($v('default_role') === $r)>{{ $r }}</option>
                    @endforeach
                </x-ui.field>
            </x-ui.card>

            <x-ui.card title="Connection options">
                <x-ui.field label="Name" name="name" :value="$v('name')" required help="Shown to admins only, for example “Staff sign-in”." />

                <x-ui.field label="Allowed email domains" name="domains" as="textarea" rows="3" :value="old('domains', $domainsText)"
                            help="One per line, for example contoso.com. Used to route people to this connection from the login page, and every sign-in must come from one of these domains. A domain can belong to one connection only." />

                <p class="ui-help">Staff only: this connection signs in your own team. Client users sign in with Microsoft sign-in (see Single sign-on).</p>

                <div class="ui-field">
                    <input type="hidden" name="enabled" value="0">
                    <label class="flex items-center gap-2"><input type="checkbox" name="enabled" value="1" @checked(old('enabled', $c->enabled))> Enabled</label>
                </div>
                <div class="ui-field">
                    <input type="hidden" name="jit_provisioning" value="0">
                    <label class="flex items-start gap-2"><input type="checkbox" name="jit_provisioning" value="1" @checked(old('jit_provisioning', $c->jit_provisioning))>
                        <span>Create accounts automatically on first sign-in<small class="ui-help" style="display:block">Off: only people who already have a DomainDash account can sign in.</small></span></label>
                </div>
                <div class="ui-field">
                    <input type="hidden" name="skip_local_mfa" value="0">
                    <label class="flex items-start gap-2"><input type="checkbox" name="skip_local_mfa" value="1" @checked(old('skip_local_mfa', $c->skip_local_mfa))>
                        <span>Trust Microsoft for MFA (skip DomainDash's own MFA for SSO sign-ins)<small class="ui-help" style="display:block"><strong>Warning:</strong> enabling this relies entirely on Entra Conditional Access enforcing MFA for this application. If no such policy exists, SSO users will sign in with a password only. Leave unticked for staff unless you have verified the policy.</small></span></label>
                </div>
                <div class="ui-field">
                    <input type="hidden" name="force_authn" value="0">
                    <label class="flex items-start gap-2"><input type="checkbox" name="force_authn" value="1" @checked(old('force_authn', $c->force_authn))>
                        <span>Always ask for Microsoft sign-in<small class="ui-help" style="display:block">Off (default): Microsoft may sign people in silently with their existing browser session. On: every sign-in asks Microsoft for credentials again (ForceAuthn). Useful on shared computers.</small></span></label>
                </div>
                <x-slot name="footer">
                    <span class="ui-card__hint">Accounts are matched by Entra object ID after the first sign-in.</span>
                    <x-ui.button type="submit" variant="primary">{{ $c->exists ? 'Save connection' : 'Create connection' }}</x-ui.button>
                </x-slot>
            </x-ui.card>
        </form>

        @if ($c->exists)
            @include('admin.sso.partials.attempts', ['attempts' => $attempts ?? collect()])
        @endif

        @if ($c->exists)
            <form id="sso-refresh" method="POST" action="{{ route('admin.sso.refresh', $c) }}">@csrf</form>
            <form method="POST" action="{{ route('admin.sso.destroy', $c) }}" onsubmit="return confirm('Delete this connection? Linked users keep their account but can no longer sign in with SSO.');">
                @csrf @method('DELETE')
                <x-ui.button type="submit" variant="danger">Delete connection</x-ui.button>
            </form>
        @endif
    </div>

    <script>
        (function () {
            var status = document.getElementById('sso-copy-status');
            function fallbackCopy(input) {
                input.focus(); input.select(); input.setSelectionRange(0, input.value.length);
                try { return document.execCommand('copy'); } catch (e) { return false; }
            }
            document.querySelectorAll('[data-sso-copy]').forEach(function (btn) {
                var label = btn.textContent;
                btn.addEventListener('click', function () {
                    var input = document.getElementById(btn.getAttribute('data-sso-copy'));
                    var done = function (ok) {
                        btn.textContent = ok ? 'Copied' : 'Press Ctrl+C';
                        if (status) { status.textContent = ok ? 'Copied to the clipboard.' : 'Copy failed: the value is selected, press Ctrl+C.'; }
                        setTimeout(function () { btn.textContent = label; }, 2000);
                    };
                    if (navigator.clipboard && window.isSecureContext) {
                        navigator.clipboard.writeText(input.value).then(function () { done(true); }, function () { done(fallbackCopy(input)); });
                    } else {
                        done(fallbackCopy(input));
                    }
                });
            });

            // Certificate upload / paste: normalise to bare Base64 and ask the server to describe it.
            var infoUrl = @json(route('admin.sso.certificate-info'));
            var token = @json(csrf_token());
            function toBase64(buf) {
                var bytes = new Uint8Array(buf), text = '';
                for (var i = 0; i < Math.min(bytes.length, 64); i++) { text += String.fromCharCode(bytes[i]); }
                if (text.indexOf('-----BEGIN') !== -1 || /^[A-Za-z0-9+\/=\s]+$/.test(text)) {
                    var full = '';
                    for (var j = 0; j < bytes.length; j++) { full += String.fromCharCode(bytes[j]); }
                    return full.replace(/-----(BEGIN|END) CERTIFICATE-----/g, '').replace(/\s+/g, '');
                }
                var bin = '';
                for (var k = 0; k < bytes.length; k++) { bin += String.fromCharCode(bytes[k]); }
                return btoa(bin); // DER
            }
            document.querySelectorAll('[data-sso-cert]').forEach(function (box) {
                var ta = box.querySelector('[data-sso-cert-text]'), out = box.querySelector('[data-sso-cert-info]'), file = box.querySelector('[data-sso-cert-file]');
                var timer;
                function describe() {
                    clearTimeout(timer);
                    timer = setTimeout(function () {
                        if (!ta.value.trim()) { out.innerHTML = ''; return; }
                        var body = new URLSearchParams(); body.set('cert', ta.value);
                        fetch(infoUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json', 'Content-Type': 'application/x-www-form-urlencoded' }, body: body })
                            .then(function (r) { return r.ok ? r.json() : null; })
                            .then(function (j) { if (j) { out.innerHTML = j.html; } });
                    }, 350);
                }
                ta.addEventListener('input', describe);
                file.addEventListener('change', function () {
                    var f = file.files[0];
                    if (!f || f.size > 20000) { if (f) { out.textContent = 'That file is too large for a certificate.'; } return; }
                    var reader = new FileReader();
                    reader.onload = function () { ta.value = toBase64(reader.result); describe(); };
                    reader.readAsArrayBuffer(f);
                });
            });
        })();
    </script>
@endsection
