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

    /**
     * The EGD account explicitly mapped to the client. There is deliberately no fallback by matching account IDs: the
     * Email Gateway Defense and BarracudaONE APIs may use different ID spaces, and a collision would show another
     * tenant's statistics. Matching IDs are only offered as a suggestion in Settings.
     */
    public static function egdAccountFor(Client $client): ?BarracudaEgdAccount
    {
        return BarracudaEgdAccount::query()->where('client_id', $client->id)->first();
    }

    /** @return array{source:string,egd:?array,widgets:array,synced_at:?\Illuminate\Support\Carbon,domains:array}|null */
    public static function forClient(Client $client): ?array
    {
        if (BarracudaSettings::egdConfigured()) {
            $egd = self::egdAccountFor($client);
            if ($egd && $egd->last_success_at && $egd->last_error === null && is_array($egd->statistics)) {
                return ['source' => self::SOURCE_EGD, 'egd' => EgdHistory::extend($egd, $egd->statistics), 'widgets' => [], 'synced_at' => $egd->last_success_at, 'domains' => (array) $egd->domains];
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
