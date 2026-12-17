<?php

namespace App\Http\Controllers;

use App\Models\BarracudaAlert;
use App\Models\BarracudaRequest;
use App\Services\Barracuda\BarracudaOverview;
use App\Services\Barracuda\BarracudaRequests;
use App\Services\Barracuda\BarracudaSettings;
use Illuminate\Http\Request;

/**
 * Read-only customer view of the Barracuda data of the user's OWN client(s) plus the request forms. Isolation: the
 * client is always chosen from $user->clients(), never from an id the browser sends. No billing, mapping or account IDs
 * of other clients reach the views. Each card needs its own permission.
 */
class CustomerBarracudaController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->isStaff()) {
            return redirect()->route('admin.barracuda.index');
        }

        $clients = $this->clients($user);
        if ($clients->isEmpty()) {
            return redirect()->route('dashboard');
        }
        $client = $clients->firstWhere('id', (int) $request->query('client', 0)) ?? $clients->first();

        $can = fn (string $p) => $user->can($p);
        $data = BarracudaOverview::client($client, (string) $request->query('severity', ''), (string) $request->query('range', '30d'));

        $types = [];
        foreach (BarracudaRequests::PERMISSIONS as $type => $perm) {
            if (BarracudaRequests::allowed($user, $type)) {
                $types[$type] = BarracudaRequest::TYPES[$type];
            }
        }

        $tabs = \App\Services\Barracuda\BarracudaTabs::available($data, [
            'stats' => $can('barracuda.stats.view'),
            'reports' => $can('barracuda.reports.view'),
            'requests' => $types !== [],
        ]);

        return view('barracuda.index', [
            'tabs' => $tabs,
            'tab' => \App\Services\Barracuda\BarracudaTabs::current($request->query('tab'), $tabs),
            'clients' => $clients,
            'client' => $client,
            'data' => $data,
            'show' => [
                'products' => $can('barracuda.products.view'),
                'alerts' => $can('barracuda.alerts.view'),
                'reports' => $can('barracuda.reports.view'),
                'stats' => $can('barracuda.stats.view'),
            ],
            'portalUrl' => $can('barracuda.portal.link') ? BarracudaSettings::portalUrl() : null,
            'requestTypes' => $types,
            'ownRequests' => BarracudaRequest::query()->where('client_id', $client->id)->latest('id')->limit(10)->get(),
            'severities' => BarracudaAlert::SEVERITIES,
        ]);
    }

    public function create(Request $request, string $type)
    {
        $user = $request->user();
        abort_unless(BarracudaRequests::allowed($user, $type), 404);
        $clients = $this->clients($user);
        abort_if($clients->isEmpty(), 404);

        return view('barracuda.request', [
            'type' => $type,
            'title' => BarracudaRequest::TYPES[$type],
            'clients' => $clients,
            'client' => $clients->firstWhere('id', (int) $request->query('client', 0)) ?? $clients->first(),
        ]);
    }

    public function store(Request $request, string $type, BarracudaRequests $requests)
    {
        $user = $request->user();
        abort_unless(BarracudaRequests::allowed($user, $type), 403);

        $data = $request->validate(['client_id' => ['required', 'integer']] + BarracudaRequests::rules($type));
        $client = $this->clients($user)->firstWhere('id', (int) $data['client_id']);
        abort_unless($client, 403);

        $error = $requests->submit($client, $user, $type, $data);
        if ($error !== null) {
            return back()->withErrors(['halo' => $error])->withInput($request->except('headers'));
        }

        return redirect()->route('barracuda.index', ['client' => $client->id])->with('status', 'Your request has been logged with our support team.');
    }

    /** The user's own clients that have a Barracuda account with products. */
    private function clients($user)
    {
        $ids = BarracudaOverview::customerClientIds($user);

        return $user->clients()->whereIn('clients.id', $ids)->orderBy('business_name')->get(['clients.id', 'clients.business_name', 'clients.halopsa_reference']);
    }
}
