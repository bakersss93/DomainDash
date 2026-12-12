<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Models\Client;
use Illuminate\Http\Request;
use App\Services\AuditLogger;
use App\Services\Synergy\SynergyWholesaleClient;
use App\Support\WhoisFormatter;

class DomainController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('viewAny', Domain::class);

        // A customer whose clients have no domains is not offered the page: back to the dashboard, quietly.
        if (! auth()->user()->isStaff() && ! \App\Support\CustomerServices::owns(auth()->user(), 'domains')) {
            return redirect()->route('dashboard');
        }

        $sort   = $request->get('sort', 'name');
        $dir    = $request->get('dir',  'asc');
        $search = $request->get('q');

        $allowedSorts = ['name', 'status', 'expiry_date', 'dns_config'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'name';
        }
        if (! in_array($dir, ['asc','desc'], true)) {
            $dir = 'asc';
        }

        $q = Domain::query()->with('client');

        if (! auth()->user()->isStaff()) {
            $clientIds = auth()->user()->clients()->pluck('clients.id');
            $q->whereIn('client_id', $clientIds);
        }

        if ($search) {
            $q->where('name', 'like', '%'.$search.'%');
        }

        $domains = $q->orderBy($sort, $dir)
            ->paginate(50)
            ->withQueryString();

        $clients = $this->visibleClients();

        return view('admin.domains.index', compact('domains', 'sort', 'dir', 'search', 'clients'));
    }

    /** Staff see every client; others only the clients they are assigned to. */
    private function visibleClients()
    {
        $user = auth()->user();

        if ($user->isStaff()) {
            return Client::orderBy('business_name')->get();
        }

        return $user->clients()->orderBy('business_name')->get();
    }

    public function show(Domain $domain)
    {
        $this->authorize('view', $domain);

        $domain->load('client');

        $dnsMap = [
            1 => 'Custom Nameservers',
            2 => 'URL & Email Forwarding',
            3 => 'Domain Parking',
            4 => 'DNS Hosting',
        ];

        $dnsLabel = null;
        if (! is_null($domain->dns_config)) {
            $code     = (int) $domain->dns_config;
            $dnsLabel = $dnsMap[$code] ?? $domain->dns_config;
        }

        $clients = $this->visibleClients();

        $whoisOverview = WhoisFormatter::overview(
            $domain->whois_data ?? [],
            $domain->name,
            $domain->whois_synced_at
        );

        $whoisText = WhoisFormatter::formatText(
            $domain->whois_data ?? [],
            $domain->name,
            $domain->whois_synced_at
        );

        $nameservers = $domain->name_servers;
        if (empty($nameservers) && !empty($whoisOverview['nameservers'])) {
            $nameservers = $whoisOverview['nameservers'];
        }

        if (is_string($nameservers)) {
            $nameservers = array_filter(array_map('trim', explode(',', $nameservers)));
        }

        $nameserverDetails = $whoisOverview['nameservers_detail'] ?? [];

        return view('admin.domains.show', compact(
            'domain',
            'dnsLabel',
            'clients',
            'whoisOverview',
            'whoisText',
            'nameservers',
            'nameserverDetails'
        ));
    }

    public function assignClient(Request $request, Domain $domain)
    {
        $this->authorize('assignClient', $domain);

        $data = $request->validate([
            'client_id' => 'nullable|integer|exists:clients,id',
        ]);

        $domain->client_id = $data['client_id'] ?: null;
        $domain->save();

        AuditLogger::logAction('domain.assign-client', $domain, "Updated client assignment for {$domain->name}.", [
            'new_values' => ['client_id' => $domain->client_id],
            'context' => ['service' => 'domains', 'function' => 'assign-client', 'client_id' => $domain->client_id],
        ]);

        return back()->with('status', 'Client assignment updated for '.$domain->name);
    }

public function authCode(Request $request, Domain $domain, SynergyWholesaleClient $synergy)
{
    $this->authorize('view', $domain);

    // Revealing an EPP code needs a recent password confirmation (same rule as the password.confirm middleware).
    $timeout = (int) config('auth.password_timeout', 10800);
    if ((time() - (int) $request->session()->get('auth.password_confirmed_at', 0)) > $timeout) {
        $request->session()->put('url.intended', route('admin.domains.show', $domain) . '#auth-code');

        return response()->json([
            'ok' => false,
            'message' => 'Password confirmation required.',
            'confirm_url' => route('password.confirm'),
        ], 423);
    }

    try {
        $code = $synergy->getDomainPassword($domain->name);

        if (!$code) {
            throw new \RuntimeException('No auth/EPP code returned from registrar');
        }

        AuditLogger::logAction('domain.auth-code-read', $domain, "EPP auth code read in the admin portal for {$domain->name}.", [
            'context' => ['service' => 'domains', 'function' => 'domain.auth-code', 'client_id' => $domain->client_id],
        ]);

        return response()->json([
            'ok'   => true,
            'code' => $code,
        ]);
    } catch (\Throwable $e) {
        report($e);

        return response()->json([
            'ok'      => false,
            'message' => 'Unable to fetch auth code.',
        ], 500);
    }
}

    public function bulkSync(\Illuminate\Http\Request $request, SynergyWholesaleClient $synergy)
{
    $page      = 1;
    $limit     = 500;
    $imported  = 0;

    do {
        $response = $synergy->listDomains($page, $limit);

        if (($response['status'] ?? null) !== 'OK') {
            // If Synergy returned an error, show it to the admin
            $msg = $response['errorMessage'] ?? 'Unknown error from Synergy listDomains';
            AuditLogger::logSystem('sync.failed', 'Manual domain bulk sync failed.', [
                'service' => 'synergy',
                'function' => 'domains.bulk-sync',
            ], [
                'new_values' => ['error' => $msg],
            ]);
            return back()->with('status', 'Bulk sync failed: ' . $msg);
        }

        $list = $response['domainList'] ?? [];

        foreach ($list as $entry) {
            // Skip not-found errors in the list
            if (($entry->status ?? '') === 'ERR_DOMAIN_NOT_FOUND') {
                continue;
            }

            $name = $entry->domainName ?? null;
            if (! $name) {
                continue;
            }

            \App\Models\Domain::updateOrCreate(
                ['name' => $name],
                [
                    'status'          => $entry->domainStatus
                                         ?? $entry->domain_status
                                         ?? null,
                    'expiry_date'     => isset($entry->domain_expiry)
                                         ? substr($entry->domain_expiry, 0, 10)
                                         : null,
                    'name_servers'    => $entry->nameServers ?? [],
                    'dns_config'      => $entry->dnsConfig   ?? null,
                    'auto_renew'      => isset($entry->autoRenew)
                        ? in_array(strtolower((string)$entry->autoRenew), ['on', 'true', '1'], true)
                        : null,
                    'transfer_status' => $entry->transfer_status ?? null,
                ]
            );

            $imported++;
        }

        $received = count($list);
        $page++;

        // If fewer than limit returned, we've reached the end.
        $hasMore = $received >= $limit;

    } while ($hasMore && $page < 1000); // hard safety cap

    AuditLogger::logSystem('sync.completed', "Manual domain bulk sync completed ({$imported} domains).", [
        'service' => 'synergy',
        'function' => 'domains.bulk-sync',
    ], [
        'new_values' => ['imported' => $imported],
    ]);

    return back()->with('status', "Bulk sync complete. Imported/updated {$imported} domains.");
}


    public function searchAvailability(Request $request, SynergyWholesaleClient $synergy)
    {
        $request->validate(['domain'=>'required']);
        $res = $synergy->checkDomain($request->domain);
        return back()->with('availability', $res);
    }

    public function renew(Request $request, SynergyWholesaleClient $synergy, Domain $domain)
    {
        $this->authorize('view', $domain);
        $request->validate(['years'=>'required|integer|min:1|max:10']);
        $res = $synergy->renewDomain($domain->name, (int)$request->years);
        AuditLogger::logAction('domain.renew', $domain, "Renewal requested for {$domain->name}.", [
            'new_values' => ['years' => (int) $request->years, 'response' => $res],
            'context' => ['service' => 'domains', 'function' => 'renew', 'client_id' => $domain->client_id],
        ]);
        return back()->with('status','Renewal requested')->with('renewal', $res);
    }

    public function transfer(Request $request, SynergyWholesaleClient $synergy)
    {
        $this->authorize('transfer', Domain::class);

        $payload = $request->validate([
            'domainName'=>'required',
            'authInfo'=>'required',
            'organisation'=>'required',
            'firstname'=>'required',
            'lastname'=>'required',
            'address'=>'required|array',
            'suburb'=>'required',
            'state'=>'required',
            'country'=>'required',
            'postcode'=>'required',
            'phone'=>'required',
            'email'=>'required|email',
            'doRenewal'=>'required',
            'idProtect'=>'required',
        ]);
        $res = $synergy->transferDomain($payload);
        AuditLogger::logSystem('domain.transfer', "Domain transfer requested for {$payload['domainName']}.", [
            'service' => 'domains',
            'function' => 'transfer',
        ], [
            'new_values' => ['domain' => $payload['domainName'], 'response' => $res],
        ]);
        return back()->with('status','Transfer initiated')->with('transfer', $res);
    }
    
    public function transferForm(Domain $domain)
    {
        return view('admin.domains.transfer', compact('domain'));
    }

    public function delete(Domain $domain)
    {
        // For now just mark as inactive/archived in our DB without touching Synergy.
        // Adjust field names to your schema.
        if ($domain->fillable && in_array('active', $domain->getFillable(), true)) {
            $domain->active = false;
            $domain->save();
        }

        return back()->with('status', 'Domain marked as deleted in DomainDash (Synergy unchanged).');
    }

}
