<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaAlert;
use App\Models\BarracudaBillingLink;
use App\Models\BarracudaProduct;
use App\Models\BarracudaRequest;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Collection;

/** Read models for the staff list / detail and the customer page. Customer callers never receive billing data. */
class BarracudaOverview
{
    public const ALERT_RANGES = ['24h' => ['Last 24 hours', 1], '3d' => ['Last 3 days', 3], '7d' => ['Last 7 days', 7], '30d' => ['Last 30 days', 30], 'all' => ['All synced alerts', null]];

    /**
     * Ids of the user's assigned clients whose Barracuda account has at least one synced product. Drives the customer
     * nav, the dashboard tile and the customer page.
     *
     * @return Collection<int,int>
     */
    public static function customerClientIds(?User $user): Collection
    {
        if (! $user || $user->isStaff()) {
            return collect();
        }

        return $user->clients()
            ->whereIn('clients.id', BarracudaAccount::query()->whereNotNull('client_id')
                ->whereIn('id', BarracudaProduct::query()->visible()->select('barracuda_account_id'))->select('client_id'))
            ->pluck('clients.id');
    }

    /** Staff list: every client with a mapped Barracuda account. */
    public static function rows(string $search = '', bool $withBilling = false): Collection
    {
        $accounts = BarracudaAccount::query()->whereNotNull('client_id')->with('client:id,business_name')
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('account_id', 'like', $like)
                    ->orWhereHas('client', fn ($c) => $c->where('business_name', 'like', $like)));
            })->get()->sortBy(fn ($a) => mb_strtolower((string) $a->client?->business_name))->values();

        $ids = $accounts->pluck('id');
        $products = BarracudaProduct::query()->visible()->whereIn('barracuda_account_id', $ids)->get()->groupBy('barracuda_account_id');
        $alerts = BarracudaAlert::query()->whereIn('barracuda_account_id', $ids)->selectRaw('barracuda_account_id, severity, count(*) as n')
            ->groupBy('barracuda_account_id', 'severity')->get()->groupBy('barracuda_account_id');

        $billing = $withBilling ? BarracudaBilling::summaryByClient($accounts->pluck('client_id')->all()) : [];

        return $accounts->map(function (BarracudaAccount $a) use ($products, $alerts, $billing) {
            $p = $products->get($a->id, collect());
            $bySeverity = collect($alerts->get($a->id, collect()))->pluck('n', 'severity')->map(fn ($n) => (int) $n)->all();

            return [
                'account' => $a,
                'client' => $a->client,
                'products' => $p->count(),
                'healthy' => $p->where('state', 'Healthy')->count(),
                'unhealthy' => $p->filter(fn ($x) => in_array($x->state, ['Unhealthy', 'ActivationFailed'], true))->count(),
                'alerts' => $bySeverity,
                'alert_total' => array_sum($bySeverity),
                'synced' => $a->last_success_at !== null,
                'billing' => $billing[$a->client_id] ?? null,
            ];
        });
    }

    /** @return array<string,mixed> everything one client's Barracuda page shows */
    public static function client(Client $client, string $severity = '', string $range = '30d'): array
    {
        $account = BarracudaAccount::query()->where('client_id', $client->id)->first();
        $range = array_key_exists($range, self::ALERT_RANGES) ? $range : '30d';
        $severity = in_array($severity, BarracudaAlert::SEVERITIES, true) ? $severity : '';

        $products = $account ? $account->products()->visible()->orderBy('product')->get() : collect();
        $allAlerts = $account ? $account->alerts()->get() : collect();
        $days = self::ALERT_RANGES[$range][1];

        $alerts = $allAlerts
            ->when($days !== null, fn ($c) => $c->filter(fn ($a) => $a->alert_time === null || $a->alert_time->gte(now()->subDays($days))))
            ->when($severity !== '', fn ($c) => $c->where('severity', $severity))
            ->sortByDesc(fn ($a) => $a->alert_time?->timestamp ?? 0)->values();

        return [
            'account' => $account,
            'products' => $products,
            'alerts' => $alerts,
            'alert_counts' => $allAlerts->groupBy('severity')->map->count()->all(),
            'reports' => $account ? $account->reports()->orderByDesc('report')->get()->keyBy('report') : collect(),
            'email' => BarracudaEmailStats::forClient($client),
            'requests' => BarracudaRequest::query()->where('client_id', $client->id)->with('user:id,name')->latest('id')->limit(25)->get(),
            'severity' => $severity,
            'range' => $range,
        ];
    }

    /** Count of a client's alerts that are Critical or High (used for badges). */
    public static function severeAlerts(array $bySeverity): int
    {
        return (int) (($bySeverity['Critical'] ?? 0) + ($bySeverity['High'] ?? 0));
    }

    public static function hasBillingLinks(int $clientId): bool
    {
        return BarracudaBillingLink::query()->where('client_id', $clientId)->exists();
    }
}
