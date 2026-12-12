<?php

namespace App\Http\Controllers;

use App\Models\Domain;
use App\Models\HostingService;
use App\Models\InternetService;
use App\Models\SslCertificate;
use App\Support\Integrations\Integrations;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;

class DashboardController extends Controller
{
    public function index(): View
    {
        $user = auth()->user();
        $search = trim((string) request('q', ''));
        $isAdmin = $user?->hasRole('Administrator') ?? false;
        $clientIds = $isAdmin ? null : $user?->clients()->pluck('clients.id');

        $domainsQuery = Domain::query()->with('client')->orderBy('name');
        $hostingQuery = HostingService::query()->with('client', 'domain')->orderBy('next_renewal_due');
        $sslQuery = SslCertificate::query()->with('client', 'domain')->orderBy('expire_date');
        // Customer-facing: only the columns a customer may see. Cost price and margin are never selected.
        $internetQuery = InternetService::query()->with('client:id,business_name', 'vocusPlan:id,name')
            ->select(['id', 'client_id', 'vocus_service_id', 'address_long', 'service_type', 'plan_id', 'vocus_plan_id', 'sell_price', 'service_status', 'last_transaction_state'])
            ->orderBy('address_long');

        if (! $isAdmin && $clientIds !== null) {
            $domainsQuery->whereIn('client_id', $clientIds);
            $hostingQuery->whereIn('client_id', $clientIds);
            $sslQuery->whereIn('client_id', $clientIds);
            $internetQuery->whereIn('client_id', $clientIds);
        }

        if ($search !== '') {
            $domainsQuery->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('status', 'like', '%'.$search.'%')
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('business_name', 'like', '%'.$search.'%');
                    });
            });

            $hostingQuery->where(function ($query) use ($search) {
                $query->where('username', 'like', '%'.$search.'%')
                    ->orWhere('plan', 'like', '%'.$search.'%')
                    ->orWhere('server', 'like', '%'.$search.'%')
                    ->orWhere('ip_address', 'like', '%'.$search.'%')
                    ->orWhereHas('domain', function ($domainQuery) use ($search) {
                        $domainQuery->where('name', 'like', '%'.$search.'%');
                    })
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('business_name', 'like', '%'.$search.'%');
                    });
            });

            $sslQuery->where(function ($query) use ($search) {
                $query->where('common_name', 'like', '%'.$search.'%')
                    ->orWhere('product_name', 'like', '%'.$search.'%')
                    ->orWhere('status', 'like', '%'.$search.'%')
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('business_name', 'like', '%'.$search.'%');
                    });
            });

            $internetQuery->where(function ($query) use ($search) {
                $query->where('address_long', 'like', '%'.$search.'%')
                    ->orWhere('plan_id', 'like', '%'.$search.'%')
                    ->orWhere('service_type', 'like', '%'.$search.'%')
                    ->orWhere('service_status', 'like', '%'.$search.'%')
                    ->orWhereHas('client', function ($clientQuery) use ($search) {
                        $clientQuery->where('business_name', 'like', '%'.$search.'%');
                    });
            });
        }

        // A product whose integration is switched off has no tile and no list (domains / hosting / SSL = Synergy, internet = Vocus).
        $synergy = Integrations::enabled(Integrations::SYNERGY);
        $vocus = Integrations::enabled(Integrations::VOCUS);

        $domains = $synergy ? $domainsQuery->limit(50)->get() : new Collection();
        $hostingServices = $synergy ? $hostingQuery->limit(50)->get() : new Collection();
        $sslCertificates = $synergy ? $sslQuery->limit(50)->get() : new Collection();
        $internetServices = $vocus ? $internetQuery->limit(50)->get() : new Collection();

        // Customers only: a Microsoft 365 tile when one of their clients has real synced packages (staff use the admin pages).
        $m365Clients = Integrations::enabled(Integrations::MICROSOFT_PARTNER) && $user && $user->can('m365.view')
            ? \App\Services\Microsoft\Licensing\M365Overview::customerClientIds($user)->count() : 0;

        $barracudaClients = Integrations::enabled(Integrations::BARRACUDA) && $user && $user->can('barracuda.view')
            ? \App\Services\Barracuda\BarracudaOverview::customerClientIds($user)->count() : 0;

        // Customers only get a tile for a service their own clients have; staff see every product's tile.
        $tiles = [];
        foreach (['domains', 'ssl', 'hosting', 'internet'] as $k) {
            $tiles[$k] = $user && \App\Support\CustomerServices::has($user, $k);
        }

        return view('dashboard', compact('tiles', 'search', 'domains', 'hostingServices', 'sslCertificates', 'internetServices', 'synergy', 'vocus', 'm365Clients', 'barracudaClients'));
    }
}
