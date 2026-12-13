@php
    use App\Services\Barracuda\BarracudaSettings;
    $b = BarracudaSettings::all();
    $e = $b['egd'];
    $configured = BarracudaSettings::configured();
    $egdOn = BarracudaSettings::egdConfigured();
    $lastRun = \App\Models\SyncRun::query()->where('provider', \App\Jobs\SyncBarracudaJob::PROVIDER)->whereNull('client_id')->latest('id')->first();
    $state = (array) \App\Models\Setting::get(\App\Services\Barracuda\BarracudaSync::STATE_KEY, []);
    $regions = ['us' => 'United States (api.barracudanetworks.com)', 'uk' => 'United Kingdom (uk.api.barracudanetworks.com)', 'other' => 'Other: URLs supplied by Barracuda'];
@endphp
@if (session('barracuda_error'))
    <x-ui.alert variant="danger" title="BarracudaONE">{{ session('barracuda_error') }} <x-ui.error-help /></x-ui.alert>
@endif

<div class="dd-set-actions dd-set-actions--start dd-set-actions--mb">
    <x-ui.help-link article="integrations/barracuda-connection" variant="primary" />
</div>

<x-ui.setup-steps title="Steps in BarracudaONE" :open="! $configured">
    <li>Sign in to <strong>BarracudaONE</strong> with an administrator of your <strong>partner (parent) account</strong> and open <strong>Global Settings &gt; Apps &amp; Credentials</strong> (also reached from <strong>API Portal</strong>).</li>
    <li>Select <strong>Create app</strong>, name it (for example <code class="ui-code">{{ config('app.name') }} integration</code>), choose your <strong>partner account</strong> as the associated account and create it.</li>
    <li>Copy the <strong>Client ID</strong> and the <strong>Client secret</strong> into the fields below. Barracuda shows the secret once: if it is lost, open the app and generate a new one (the old secret stops working at once).</li>
    <li>On the app's details page copy the <strong>Associated account</strong> number into <strong>Parent account ID</strong>. For a partner app this is the account whose child accounts are your customers.</li>
    <li>Select <strong>Save connection</strong>, then <strong>Test connection</strong>, then <strong>Sync now</strong>, and map each Barracuda account to a client on the <strong>Accounts</strong> tab.</li>
</x-ui.setup-steps>

<x-ui.card title="Values for BarracudaONE" description="The connection is read-only and needs no permissions to be chosen: the app can only read the data of its associated account and that account's child accounts.">
    <div class="ui-stack">
        <x-ui.permission-list heading="API scope requested" type="OAuth 2.0" :items="['read:barracuda_one']" note="Requested automatically: the app uses the client credentials grant and the secret is sent in the request body. Nothing to configure in Barracuda." />
        <x-ui.copy-field id="barracuda-host" label="API host (fixed)" value="https://data.barracudanetworks.com/b1" hint="Only this host is ever contacted with your credentials; redirects are never followed." />
    </div>
</x-ui.card>

<form method="POST" action="{{ route('admin.barracuda.settings.update') }}">
    @csrf
    <x-ui.card title="BarracudaONE partner connection" description="One partner credential lists all of your customers' Barracuda accounts.">
        <div class="dd-set-form">
            <x-settings.input label="Client ID" name="client_id" :value="$b['client_id']" autocomplete="off" />
            <x-settings.input label="Client secret" name="client_secret" :value="$b['client_secret']" :secret="true" placeholder="Set or update the client secret" help="Stored encrypted and never shown again. Leave as is to keep the stored secret." />
            <x-settings.input label="Parent account ID" name="parent_account_id" :value="$b['parent_account_id']" placeholder="Number from Apps & Credentials" autocomplete="off" help="The partner account whose child accounts are listed." />
            <x-settings.input label="Quarantine portal URL" name="portal_url" :value="$b['portal_url']" :wide="true" placeholder="{{ BarracudaSettings::SUGGESTED_PORTAL_URL }}" help="Where users manage their own quarantined email (shown as a link to customers who may use it). Must be https on barracudanetworks.com. Australia: https://au.ess.barracudanetworks.com/ (from Barracuda's Email Gateway Defense documentation). Leave empty to hide the link." />
        </div>
        <x-slot name="footer">
            <div class="dd-set-actions"><x-ui.button type="submit">Save connection</x-ui.button></div>
        </x-slot>
    </x-ui.card>
</form>

<x-ui.card title="Test and sync" description="Test gets a token and reads the child account list. Sync now reads products, alerts and reports for every mapped client.">
    <div class="dd-set-actions dd-set-actions--start">
        <form method="POST" action="{{ route('admin.barracuda.settings.test') }}">@csrf
            <x-ui.button type="submit" variant="secondary" :disabled="! $configured">Test connection</x-ui.button>
        </form>
        <form method="POST" action="{{ route('admin.barracuda.settings.sync') }}">@csrf
            <x-ui.button type="submit" :disabled="! $configured">Sync now</x-ui.button>
        </form>
    </div>
    <p class="dd-set-help dd-set-help--top">
        @if (! $configured)
            Save the connection first.
        @elseif ($lastRun)
            Last sync: <x-ui.badge :status="$lastRun->status" /> {{ ($lastRun->finished_at ?? $lastRun->created_at)?->diffForHumans() }}@if ($lastRun->error) &mdash; {{ \App\Support\Help\HelpHint::strip($lastRun->error) }} @if ($lastRun->status !== 'ok')<x-ui.error-help :article="\App\Support\Help\HelpHint::BARRACUDA" />@endif @endif
        @else
            No sync has run yet.
        @endif
        A recurring sync can be enabled under Sync scheduler.
    </p>
</x-ui.card>

<form method="POST" action="{{ route('admin.barracuda.settings.egd') }}">
    @csrf
    <x-ui.card title="Email Gateway Defense API (beta, optional)" description="A separate Barracuda API with email statistics and domains. Barracuda documents it for the United States and United Kingdom only; if your region is not listed, ask Barracuda for the URLs and choose Other. When it works, email statistics come from here; otherwise from the BarracudaONE Value report.">
        <div class="dd-set-form">
            <x-settings.check label="Use the Email Gateway Defense API" name="enabled" :checked="$e['enabled']" help="Off by default. Turning it off keeps the stored credentials." />
            <x-settings.select label="Region" name="region" :options="$regions" :value="$e['region']" :wide="true" help="US and UK URLs are built in. Other needs both URLs below." />
            <x-settings.input label="API base URL (Other only)" name="api_base_url" :value="$e['api_base_url']" :wide="true" placeholder="https://api.example.barracudanetworks.com" help="https, host ends with .barracudanetworks.com, no path." />
            <x-settings.input label="Token URL (Other only)" name="egd_auth_url" :value="$e['egd_auth_url']" :wide="true" placeholder="https://login.example.barracudanetworks.com/token" help="https, host ends with .barracudanetworks.com." />
            <x-settings.input label="Client ID" name="client_id" :value="$e['client_id']" autocomplete="off" help="Created in the Barracuda Token Service (US: login.bts.barracudanetworks.com/register, UK: uk.login.bts.barracudanetworks.com/register) with the ess:account:read scope." />
            <x-settings.input label="Client secret" name="client_secret" :value="$e['client_secret']" :secret="true" placeholder="Set or update the client secret" help="Stored encrypted and never shown again." />
        </div>
        <x-slot name="footer">
            <div class="dd-set-actions">
                <x-ui.button type="submit">Save API settings</x-ui.button>
            </div>
        </x-slot>
    </x-ui.card>
</form>
<x-ui.card title="Test the Email Gateway Defense API">
    <div class="dd-set-actions dd-set-actions--start">
        <form method="POST" action="{{ route('admin.barracuda.settings.egd.test') }}">@csrf
            <x-ui.button type="submit" variant="secondary" :disabled="! $egdOn">Test API</x-ui.button>
        </form>
    </div>
    <p class="dd-set-help dd-set-help--top">
        @if (! $egdOn) Enable and save the API settings first. @elseif (! empty($state['egd_error'])) Last read: {{ \App\Support\Help\HelpHint::strip($state['egd_error']) }} <x-ui.error-help :article="\App\Support\Help\HelpHint::BARRACUDA" /> @elseif (! empty($state['egd_at'])) Last read {{ \Illuminate\Support\Carbon::parse($state['egd_at'])->diffForHumans() }}: OK. @else Not read yet; it runs with Sync now. @endif
    </p>
</x-ui.card>
