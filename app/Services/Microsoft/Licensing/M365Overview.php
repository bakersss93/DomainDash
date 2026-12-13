<?php

namespace App\Services\Microsoft\Licensing;

use App\Models\Client;
use App\Models\M365BillingLink;
use App\Models\M365Subscription;
use App\Models\M365UserLicense;
use Illuminate\Support\Collection;

/**
 * Read models for the staff list / detail and the customer page. Customer callers pass includeBilling = false and
 * never receive anything about Halo or quantities billed.
 */
class M365Overview
{
    /**
     * Ids of the user's assigned clients that have a mapped tenant AND at least one real (non-pool) synced package.
     * Free/trial pool SKUs and a tenant that was never read do not count. Drives the customer nav, the dashboard
     * tile and the customer page, so a customer only ever sees Microsoft 365 when there is something to show.
     *
     * @return Collection<int,int>
     */
    public static function customerClientIds(?\App\Models\User $user): Collection
    {
        if (! $user || $user->isStaff()) {
            return collect();
        }

        return $user->clients()
            ->whereNotNull('clients.microsoft_tenant_id')->where('clients.microsoft_tenant_id', '!=', '')
            ->whereIn('clients.id', M365Subscription::query()->where('prepaid_enabled', '<', 10000)->select('client_id'))
            ->pluck('clients.id');
    }

    /** Clients that have a Microsoft tenant mapped, with their licence summary (staff list). */
    public static function rows(string $search = '', bool $onlyWarnings = false): Collection
    {
        $clients = Client::query()
            ->whereNotNull('microsoft_tenant_id')->where('microsoft_tenant_id', '!=', '')
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $q->where(fn ($w) => $w->where('business_name', 'like', $like)->orWhere('microsoft_tenant_id', 'like', $like));
            })
            ->with('m365State')
            ->orderBy('business_name')
            ->get(['id', 'business_name', 'microsoft_tenant_id']);

        $ids = $clients->pluck('id');
        $subs = M365Subscription::query()->whereIn('client_id', $ids)->get()->groupBy('client_id');
        $disabled = M365UserLicense::query()->whereIn('client_id', $ids)->where('account_enabled', false)->selectRaw('client_id, count(*) as n')->groupBy('client_id')->pluck('n', 'client_id');
        $links = M365BillingLink::query()->whereIn('client_id', $ids)->get()->groupBy('client_id');

        $rows = $clients->map(function (Client $c) use ($subs, $disabled, $links) {
            $summary = self::summary($subs->get($c->id, collect()), (int) ($disabled[$c->id] ?? 0));
            $billing = self::billingSummary($subs->get($c->id, collect()), $links->get($c->id, collect()));

            return [
                'client' => $c, 'state' => $c->m365State, 'summary' => $summary, 'billing' => $billing,
                'synced' => $subs->has($c->id),
                'warning_count' => $summary['warning_count'] + $billing['mismatches'] + ($c->m365State?->last_error_reason ? 1 : 0),
            ];
        });

        return $onlyWarnings ? $rows->filter(fn ($r) => $r['warning_count'] > 0)->values() : $rows;
    }

    /**
     * @param Collection<int,M365Subscription> $subs
     *
     * @return array{packages:int,total:int,assigned:int,available:int,suspended:int,over_assigned:int,disabled_licensed:int,warning_count:int}
     */
    public static function summary(Collection $subs, int $disabledLicensed): array
    {
        $counted = $subs->reject(fn (M365Subscription $s) => $s->isPool());
        $suspended = $subs->filter(fn (M365Subscription $s) => $s->health() !== 'enabled')->count();
        $over = $counted->filter(fn (M365Subscription $s) => $s->assigned() > $s->total())->count();
        $available = $counted->sum(fn (M365Subscription $s) => $s->available());

        return [
            'packages' => $subs->count(),
            'total' => (int) $counted->sum(fn (M365Subscription $s) => $s->total()),
            'assigned' => (int) $counted->sum(fn (M365Subscription $s) => $s->assigned()),
            'available' => (int) $available,
            'suspended' => $suspended,
            'over_assigned' => $over,
            'disabled_licensed' => $disabledLicensed,
            'warning_count' => $suspended + ($available > 0 ? 1 : 0) + ($disabledLicensed > 0 ? 1 : 0) + $over,
        ];
    }

    /** @return array{mismatches:int,unlinked:int,linked:int} counted over the packages that count toward totals */
    public static function billingSummary(Collection $subs, Collection $links): array
    {
        $byRef = $links->keyBy('sku_id');
        $mismatch = $unlinked = $linked = 0;
        foreach ($subs->reject(fn (M365Subscription $s) => $s->isPool() || $s->total() === 0) as $s) {
            $cmp = M365Billing::compare($s, $byRef->get($s->sku_id));
            match ($cmp['status']) {
                'mismatch' => [$mismatch++, $linked++],
                'match', 'unknown' => $linked++,
                default => $unlinked++,
            };
        }

        return ['mismatches' => $mismatch, 'unlinked' => $unlinked, 'linked' => $linked];
    }

    /**
     * Everything the client detail / customer page shows.
     *
     * @return array{subscriptions:Collection,summary:array,users:Collection,names:array<string,string>,billing:array<string,array>,links:Collection,state:mixed,licensed_users:int}
     */
    public static function client(Client $client, bool $includeBilling, string $search = '', string $filter = ''): array
    {
        $subs = $client->m365Subscriptions()->orderBy('friendly_name')->orderBy('sku_part_number')->get();
        $names = $subs->mapWithKeys(fn (M365Subscription $s) => [$s->sku_id => $s->displayName()])->all();

        $usersQuery = $client->m365UserLicenses()->orderBy('display_name')->orderBy('user_principal_name');
        $all = (clone $usersQuery)->get();
        $disabledLicensed = $all->where('account_enabled', false)->count();

        $users = $all->filter(function (M365UserLicense $u) use ($search, $filter) {
            if ($search !== '' && ! str_contains(mb_strtolower($u->display_name.' '.$u->user_principal_name), mb_strtolower($search))) {
                return false;
            }

            return match ($filter) {
                'disabled' => ! $u->account_enabled,
                'multiple' => count((array) $u->sku_ids) > 1,
                default => true,
            };
        })->values();

        $links = $includeBilling ? M365BillingLink::query()->where('client_id', $client->id)->get()->keyBy('sku_id') : collect();
        $billing = [];
        if ($includeBilling) {
            foreach ($subs as $s) {
                $billing[$s->sku_id] = M365Billing::compare($s, $links->get($s->sku_id));
            }
        }

        return [
            'subscriptions' => $subs,
            'summary' => self::summary($subs, $disabledLicensed),
            'users' => $users,
            'names' => $names,
            'billing' => $billing,
            'links' => $links,
            'state' => $client->m365State,
            'licensed_users' => $all->count(),
        ];
    }
}
