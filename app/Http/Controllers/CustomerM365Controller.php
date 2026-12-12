<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\M365Subscription;
use App\Services\Microsoft\Licensing\M365Overview;
use Illuminate\Http\Request;

/**
 * Read-only customer view of the Microsoft 365 licences of the user's own client(s). Isolation: the client must be
 * one of the user's assigned clients (M365SubscriptionPolicy). No billing, cost, Halo or sync internals are passed
 * to the view: only the data the page shows.
 */
class CustomerM365Controller extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        if ($user->isStaff()) {
            return redirect()->route('admin.m365.index');
        }
        $this->authorize('viewAny', M365Subscription::class);

        // Only clients with real synced packages; with none the page is not offered, so send them home quietly.
        $ids = M365Overview::customerClientIds($user);
        if ($ids->isEmpty()) {
            return redirect()->route('dashboard');
        }
        $clients = $user->clients()->whereIn('clients.id', $ids)
            ->orderBy('business_name')->get(['clients.id', 'clients.business_name', 'clients.microsoft_tenant_id']);

        $requested = (int) $request->query('client', 0);
        /** @var Client $client */
        $client = $clients->firstWhere('id', $requested) ?? $clients->first();
        $this->authorize('viewClient', [M365Subscription::class, $client]);

        $search = trim(mb_substr((string) $request->query('q', ''), 0, 100));
        $filter = in_array($request->query('filter'), ['disabled', 'multiple'], true) ? $request->query('filter') : '';
        $data = M365Overview::client($client, false, $search, $filter);

        return view('m365.index', [
            'clients' => $clients,
            'client' => $client,
            'subscriptions' => $data['subscriptions'],
            'summary' => $data['summary'],
            'users' => $data['users'],
            'names' => $data['names'],
            'lastSynced' => $client->m365State?->last_success_at,
            'q' => $search,
            'filter' => $filter,
        ]);
    }
}
