<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BarracudaAccount;
use App\Models\BarracudaEgdAccount;
use App\Models\Client;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Barracuda\BarracudaBilling;
use App\Services\Barracuda\BarracudaClient;
use App\Services\Barracuda\BarracudaException;
use App\Services\Barracuda\BarracudaMapper;
use App\Services\Barracuda\BarracudaSettings;
use App\Services\Barracuda\BarracudaSuggester;
use App\Services\Barracuda\BarracudaUrl;
use App\Services\Barracuda\EgdClient;
use App\Services\Sync\SyncDispatcher;
use App\Support\Help\HelpHint;
use App\Support\Redactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Settings > Barracuda. Routes sit inside the Administrator-only admin group and need barracuda.manage (see routes/web.php). */
class BarracudaSettingsController extends Controller
{
    private function back(string $tab, string $key, string $message): RedirectResponse
    {
        $redirect = redirect()->route('admin.settings.area', ['area' => 'barracuda', 'tab' => $tab])->with($key, $message);

        // Errors link to the setup guide (rendered as a permission-gated link, never as HTML in the message).
        return $key === 'barracuda_error' ? $redirect->with('error_help', HelpHint::BARRACUDA) : $redirect;
    }

    /** Keep the stored value when the form sends nothing or the mask placeholder. */
    private function secret(?string $submitted, string $stored): array
    {
        $submitted = (string) $submitted;
        $keep = $submitted === '' || $submitted === Redactor::FORM_MASK;

        return [$keep ? $stored : $submitted, ! $keep];
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'client_id' => ['required', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]+$/'],
            'client_secret' => ['nullable', 'string', 'max:500'],
            'parent_account_id' => ['required', 'regex:/^[1-9][0-9]{0,17}$/'],
            'portal_url' => ['nullable', 'string', 'max:500'],
        ], [
            'client_id.regex' => 'The client ID may only contain letters, digits and . _ -',
            'parent_account_id.regex' => 'The parent account ID must be a number (shown on the app in Barracuda under Apps & credentials).',
        ]);

        $portal = trim((string) ($data['portal_url'] ?? ''));
        if ($portal !== '' && ! BarracudaUrl::isBarracuda($portal)) {
            throw ValidationException::withMessages(['portal_url' => 'The portal URL must be an https address on barracudanetworks.com, for example '.BarracudaSettings::SUGGESTED_PORTAL_URL]);
        }

        $current = BarracudaSettings::all();
        [$secret, $changed] = $this->secret($data['client_secret'] ?? null, (string) $current['client_secret']);

        $new = array_replace($this->stored(), [
            'client_id' => trim($data['client_id']),
            'client_secret' => $secret,
            'parent_account_id' => trim($data['parent_account_id']),
            'portal_url' => $portal,
        ]);
        Setting::put(BarracudaSettings::KEY, $new);
        app(BarracudaClient::class)->forgetToken();

        AuditLogger::logSystem('barracuda.settings.updated', 'Barracuda connection settings updated.', ['function' => 'barracuda-settings', 'automated' => false], [
            'old_values' => ['client_id' => $current['client_id'], 'parent_account_id' => $current['parent_account_id'], 'portal_url' => $current['portal_url']],
            'new_values' => ['client_id' => $new['client_id'], 'parent_account_id' => $new['parent_account_id'], 'portal_url' => $new['portal_url'], 'client_secret_changed' => $changed],
        ]);

        return $this->back('connection', 'success', 'Barracuda connection saved.');
    }

    public function test(): RedirectResponse
    {
        if (! BarracudaSettings::configured()) {
            return $this->back('connection', 'barracuda_error', 'Save the client ID, client secret and parent account ID first.');
        }

        try {
            $r = app(BarracudaClient::class)->test();
        } catch (BarracudaException $e) {
            AuditLogger::logSystem('barracuda.sync.test_failed', 'Barracuda connection test failed.', ['function' => 'barracuda-test', 'automated' => false], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()],
            ]);

            return $this->back('connection', 'barracuda_error', 'Connection test failed: '.$e->getMessage());
        }

        AuditLogger::logSystem('barracuda.sync.test_ok', 'Barracuda connection test succeeded.', ['function' => 'barracuda-test', 'automated' => false]);

        return $this->back('connection', 'success', "Connection OK: a token was issued and {$r['accounts']} child ".\Illuminate\Support\Str::plural('account', $r['accounts']).' can be read.');
    }

    public function updateEgd(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'region' => ['required', Rule::in(BarracudaSettings::EGD_REGIONS)],
            'api_base_url' => ['nullable', 'string', 'max:300'],
            'egd_auth_url' => ['nullable', 'string', 'max:300'],
            'client_id' => ['nullable', 'string', 'max:200', 'regex:/^[A-Za-z0-9._-]*$/'],
            'client_secret' => ['nullable', 'string', 'max:500'],
        ]);

        $other = $data['region'] === 'other';
        $api = rtrim(trim((string) ($data['api_base_url'] ?? '')), '/');
        $auth = trim((string) ($data['egd_auth_url'] ?? ''));
        if ($other) {
            if (! BarracudaUrl::isApiRoot($api)) {
                throw ValidationException::withMessages(['api_base_url' => 'The API base URL must be an https address whose host ends with .barracudanetworks.com, with no path.']);
            }
            if (! BarracudaUrl::isTokenUrl($auth)) {
                throw ValidationException::withMessages(['egd_auth_url' => 'The token URL must be an https address whose host ends with .barracudanetworks.com.']);
            }
        }

        $current = BarracudaSettings::egd();
        [$secret, $changed] = $this->secret($data['client_secret'] ?? null, (string) $current['client_secret']);

        $egd = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'region' => $data['region'],
            'api_base_url' => $other ? $api : '',
            'egd_auth_url' => $other ? $auth : '',
            'client_id' => trim((string) ($data['client_id'] ?? '')),
            'client_secret' => $secret,
        ];
        Setting::put(BarracudaSettings::KEY, array_replace($this->stored(), ['egd' => $egd]));
        app(EgdClient::class)->forgetToken();

        AuditLogger::logSystem('barracuda.egd.settings_updated', 'Email Gateway Defense API settings updated.', ['function' => 'barracuda-egd-settings', 'automated' => false], [
            'old_values' => ['enabled' => $current['enabled'], 'region' => $current['region'], 'api_base_url' => $current['api_base_url'], 'client_id' => $current['client_id']],
            'new_values' => ['enabled' => $egd['enabled'], 'region' => $egd['region'], 'api_base_url' => $egd['api_base_url'], 'client_id' => $egd['client_id'], 'client_secret_changed' => $changed],
        ]);

        return $this->back('connection', 'success', 'Email Gateway Defense API settings saved.');
    }

    public function testEgd(): RedirectResponse
    {
        if (! BarracudaSettings::egdConfigured()) {
            return $this->back('connection', 'barracuda_error', 'Enable and save the Email Gateway Defense API settings first (client ID, secret and, for Other, both URLs).');
        }

        try {
            $r = app(EgdClient::class)->test();
        } catch (BarracudaException $e) {
            AuditLogger::logSystem('barracuda.egd.test_failed', 'Email Gateway Defense API test failed.', ['function' => 'barracuda-egd-test', 'automated' => false], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()],
            ]);

            return $this->back('connection', 'barracuda_error', 'Email Gateway Defense API test failed: '.$e->getMessage());
        }

        AuditLogger::logSystem('barracuda.egd.test_ok', 'Email Gateway Defense API test succeeded.', ['function' => 'barracuda-egd-test', 'automated' => false]);

        return $this->back('connection', 'success', "Email Gateway Defense API OK: a token was issued and {$r['accounts']} ".\Illuminate\Support\Str::plural('account', $r['accounts']).' can be read.');
    }

    public function updateRequests(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'ticket_category' => ['required', 'string', 'max:120'],
            'requests' => ['nullable', 'array'],
        ]);

        $flags = [];
        foreach (BarracudaSettings::REQUEST_TYPES as $type) {
            $flags[$type] = filter_var($data['requests'][$type] ?? false, FILTER_VALIDATE_BOOL);
        }
        $old = BarracudaSettings::all();
        Setting::put(BarracudaSettings::KEY, array_replace($this->stored(), ['ticket_category' => trim($data['ticket_category']), 'requests' => $flags]));

        AuditLogger::logSystem('barracuda.requests.updated', 'Barracuda request settings updated.', ['function' => 'barracuda-settings', 'automated' => false], [
            'old_values' => ['ticket_category' => $old['ticket_category'], 'requests' => $old['requests']],
            'new_values' => ['ticket_category' => trim($data['ticket_category']), 'requests' => $flags],
        ]);

        return $this->back('requests', 'success', 'Request settings saved.');
    }

    public function updateBilling(Request $request): RedirectResponse
    {
        $data = $request->validate(['flag_unbilled' => ['nullable', 'boolean'], 'hints' => ['nullable', 'array'], 'hints.*' => ['nullable', 'string', 'max:120']]);

        $hints = [];
        foreach (array_keys((array) config('barracuda.products')) as $code) {
            $h = trim((string) ($data['hints'][$code] ?? ''));
            if ($h !== '') {
                $hints[$code] = $h;
            }
        }
        $new = ['flag_unbilled' => (bool) ($data['flag_unbilled'] ?? false), 'hints' => $hints];
        Setting::put(BarracudaBilling::SETTING, $new);

        AuditLogger::logSystem('barracuda.billing.settings_updated', 'Barracuda billing settings updated.', ['function' => 'barracuda-billing-settings', 'automated' => false], ['new_values' => $new]);

        return $this->back('billing', 'success', 'Billing settings saved.');
    }

    public function sync(Request $request, SyncDispatcher $dispatcher): RedirectResponse
    {
        if (! BarracudaSettings::configured()) {
            return $this->back('connection', 'barracuda_error', 'Configure the Barracuda connection before syncing.');
        }

        $dispatcher->refreshBarracuda(null, $request->user()?->id);

        return $this->back('accounts', 'success', 'Sync queued. The account list updates when the queue worker finishes (reload to see it).');
    }

    public function map(Request $request, BarracudaAccount $account, BarracudaMapper $mapper): RedirectResponse|JsonResponse
    {
        return $this->doMap($request, $account, $mapper);
    }

    public function clear(Request $request, BarracudaAccount $account, BarracudaMapper $mapper): RedirectResponse|JsonResponse
    {
        $mapper->clear($account);

        return $this->respond($request, $account, 'Mapping removed.');
    }

    public function mapEgd(Request $request, BarracudaEgdAccount $egd, BarracudaMapper $mapper): RedirectResponse|JsonResponse
    {
        return $this->doMap($request, $egd, $mapper);
    }

    public function clearEgd(Request $request, BarracudaEgdAccount $egd, BarracudaMapper $mapper): RedirectResponse|JsonResponse
    {
        $mapper->clear($egd);

        return $this->respond($request, $egd, 'Mapping removed.');
    }

    private function doMap(Request $request, BarracudaAccount|BarracudaEgdAccount $account, BarracudaMapper $mapper): RedirectResponse|JsonResponse
    {
        $client = mb_strlen((string) $request->input('client')) > 300 ? null : $this->resolveClient(trim((string) $request->input('client', '')));
        if ($client === null) {
            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => 'Choose a client from the list.'], 422)
                : $this->back('accounts', 'barracuda_error', 'Choose a client from the list.');
        }

        $mapper->map($account, $client);

        return $this->respond($request, $account, ($account->name ?: 'The account')." is mapped to {$client->business_name}.");
    }

    /** JSON for the in-place update on the Accounts tab: the changed row plus the other rows on the page (suggestions can change). */
    private function respond(Request $request, BarracudaAccount|BarracudaEgdAccount $changed, string $message): RedirectResponse|JsonResponse
    {
        if (! $request->expectsJson()) {
            return $this->back('accounts', 'success', $message);
        }

        $egd = $changed instanceof BarracudaEgdAccount;
        $class = $egd ? BarracudaEgdAccount::class : BarracudaAccount::class;
        $ids = collect((array) $request->input('rows', []))
            ->filter(fn ($id) => is_scalar($id) && ctype_digit((string) $id))->map(fn ($id) => (int) $id)->push($changed->id)->unique()->take(100)->values();

        $free = $egd
            ? Client::query()->whereNotIn('id', BarracudaEgdAccount::query()->whereNotNull('client_id')->select('client_id'))
            : Client::query()->whereNotIn('id', BarracudaAccount::query()->whereNotNull('client_id')->select('client_id'));
        $unmappedClients = $free->orderBy('business_name')->get(['id', 'business_name']);
        $suggester = app(BarracudaSuggester::class);

        $rows = [];
        foreach ($class::query()->with('client:id,business_name')->whereIn('id', $ids)->get() as $a) {
            $rows[$a->id] = view('admin.settings.tabs.barracuda._account-row', ['a' => $a, 'kind' => $egd ? 'egd' : 'one', 'suggester' => $suggester, 'unmappedClients' => $unmappedClients])->render();
        }

        return response()->json(['ok' => true, 'message' => $message, 'rows' => $rows, 'mapped' => $class::query()->whereNotNull('client_id')->count(), 'kind' => $egd ? 'egd' : 'one']);
    }

    /** Accepts a client id, or the datalist text "Business name (#id)". */
    private function resolveClient(string $input): ?Client
    {
        if (preg_match('/#(\d+)\)?$/', $input, $m)) {
            return Client::find((int) $m[1]);
        }
        if (ctype_digit($input)) {
            return Client::find((int) $input);
        }
        $matches = Client::query()->where('business_name', $input)->limit(2)->get();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** The stored setting exactly as saved (without defaults), so a save never writes defaults it did not own. */
    private function stored(): array
    {
        return array_replace_recursive(BarracudaSettings::all(), []);
    }
}
