<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ApiKey;

class ApiKeysController extends Controller
{
    public function index()
    {
        $keys = ApiKey::orderBy('created_at','desc')->get();
        $offIntegrations = collect(\App\Support\Integrations\OpenApiFilter::disabled())
            ->mapWithKeys(fn ($k) => [\App\Support\Integrations\Integrations::name($k) => \App\Support\Settings\SettingsAreas::href(\App\Support\Integrations\Integrations::area($k))])->all();
        return view('apikeys.index', compact('keys', 'offIntegrations'));
    }

    public function store(Request $request)
    {
        $validScopes = array_keys(\App\Models\ApiKey::SCOPES);

        $data = $request->validate([
            'name'                => 'required|string|max:255',
            'allowed_ips'         => 'nullable|string',
            'rate_limit_per_hour' => 'required|integer|min:1|max:100000',
            'scopes'              => 'required|array|min:1',
            'scopes.*'            => 'string|in:' . implode(',', $validScopes),
            'expires_in_days'     => 'nullable|integer|min:1|max:3650',
        ]);
        $gen = ApiKey::generate();
        // Keys expire by default; API_KEY_DEFAULT_EXPIRY_DAYS=0 restores never-expiring keys.
        $days = (int) ($data['expires_in_days'] ?? config('domaindash.api_keys.default_expiry_days', 365));
        $plain = $gen['plain'];
        ApiKey::create([
            'name'=>$data['name'],
            'key_prefix'=>$gen['prefix'],
            'key_hash'=>$gen['hash'],
            'allowed_ips'=>$data['allowed_ips'] ?? null,
            'rate_limit_per_hour'=>$data['rate_limit_per_hour'],
            'scopes'=>$data['scopes'],
            'active'=>true,
            'expires_at'=>$days > 0 ? now()->addDays($days) : null,
        ]);
        return back()->with('new_api_key', $plain);
    }

    public function update(Request $request, ApiKey $key)
    {
        $validScopes = array_keys(\App\Models\ApiKey::SCOPES);

        $data = $request->validate([
            'allowed_ips'         => 'nullable|string',
            'rate_limit_per_hour' => 'required|integer|min:1|max:100000',
            'scopes'              => 'required|array|min:1',
            'scopes.*'            => 'string|in:' . implode(',', $validScopes),
        ]);

        $key->update([
            'allowed_ips'         => $data['allowed_ips'] ?? null,
            'rate_limit_per_hour' => $data['rate_limit_per_hour'],
            'scopes'              => $data['scopes'],
        ]);

        return back()->with('status', 'API key updated.');
    }

    public function destroy(ApiKey $key)
    {
        $key->delete();
        return back()->with('status', 'API key deleted.');
    }

    public function deactivate(ApiKey $key)
    {
        $key->update(['active' => false]);
        return back()->with('status', 'API key deactivated.');
    }

    public function reactivate(ApiKey $key)
    {
        $key->update(['active' => true]);
        return back()->with('status', 'API key reactivated.');
    }

    public function regenerate(ApiKey $key)
    {
        $gen = ApiKey::generate();
        $plain = $gen['plain'];
        $key->update(['key_prefix' => $gen['prefix'], 'key_hash' => $gen['hash']]);
        return back()->with('new_api_key', $plain);
    }
}
