<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaEgdAccount;
use App\Models\BarracudaReport;
use App\Models\Client;

/**
 * Where a client's email statistics come from: the Email Gateway Defense API when it is configured and its last read of
 * this account worked, otherwise the email widgets of the BarracudaONE ValueReport, otherwise nothing (the page shows
 * a friendly "not available" state).
 */
class BarracudaEmailStats
{
    public const SOURCE_EGD = 'egd';
    public const SOURCE_REPORT = 'report';

    /** The EGD account that belongs to the client: its own mapping, else the account with the same ID as its BarracudaONE account. */
    public static function egdAccountFor(Client $client): ?BarracudaEgdAccount
    {
        $own = BarracudaEgdAccount::query()->where('client_id', $client->id)->first();
        if ($own) {
            return $own;
        }
        $one = BarracudaAccount::query()->where('client_id', $client->id)->first();

        return $one ? BarracudaEgdAccount::query()->where('account_id', $one->account_id)->whereNull('client_id')->first() : null;
    }

    /** @return array{source:string,egd:?array,widgets:array,synced_at:?\Illuminate\Support\Carbon,domains:array}|null */
    public static function forClient(Client $client): ?array
    {
        if (BarracudaSettings::egdConfigured()) {
            $egd = self::egdAccountFor($client);
            if ($egd && $egd->last_success_at && $egd->last_error === null && is_array($egd->statistics)) {
                return ['source' => self::SOURCE_EGD, 'egd' => $egd->statistics, 'widgets' => [], 'synced_at' => $egd->last_success_at, 'domains' => (array) $egd->domains];
            }
        }

        $account = BarracudaAccount::query()->where('client_id', $client->id)->first();
        $report = $account?->reports()->where('report', 'ValueReport')->first();
        $widgets = $report instanceof BarracudaReport ? BarracudaWidgets::emailWidgets((array) $report->widgets) : [];
        if ($widgets !== []) {
            return ['source' => self::SOURCE_REPORT, 'egd' => null, 'widgets' => $widgets, 'synced_at' => $report->synced_at, 'domains' => []];
        }

        return null;
    }
}
