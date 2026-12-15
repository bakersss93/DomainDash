<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaEgdAccount;
use App\Models\BarracudaEgdDaily;

/**
 * The EGD API returns at most 30 daily blocks, so each sync also stores every day it saw. Days accumulate (the current,
 * partial day is overwritten until it completes), which lets the charts offer 60 and 90 day ranges as history builds up.
 */
final class EgdHistory
{
    public const KEEP_DAYS = 180;

    /** @param array{inbound?:array,outbound?:array} $stats  reduced statistics (EgdStatistics::reduce) */
    public static function record(BarracudaEgdAccount $account, array $stats): void
    {
        $now = now();
        $rows = [];
        foreach (['inbound', 'outbound'] as $direction) {
            $dir = (array) ($stats[$direction] ?? []);
            $threatDaily = (array) ($dir['threat_daily'] ?? []);
            foreach ((array) ($dir['daily'] ?? []) as $day => $actions) {
                $rows[] = [
                    'barracuda_egd_account_id' => $account->id, 'day' => $day, 'direction' => $direction,
                    'actions' => json_encode($actions), 'threats' => json_encode($threatDaily[$day] ?? []),
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            BarracudaEgdDaily::query()->upsert($chunk, ['barracuda_egd_account_id', 'day', 'direction'], ['actions', 'threats', 'updated_at']);
        }
        BarracudaEgdDaily::query()->where('barracuda_egd_account_id', $account->id)->where('day', '<', now()->subDays(self::KEEP_DAYS)->toDateString())->delete();
    }

    /**
     * The stored statistics with their daily series extended by the archive, in the same shape. Returns the input unchanged
     * when the archive holds nothing more than the API window.
     */
    public static function extend(BarracudaEgdAccount $account, array $stats): array
    {
        $rows = BarracudaEgdDaily::query()->where('barracuda_egd_account_id', $account->id)->orderBy('day')->get();
        if ($rows->isEmpty()) {
            return $stats;
        }
        $out = $stats;
        $maxDays = 0;
        foreach (['inbound' => 'inbound', 'outbound' => 'outbound'] as $direction) {
            $dir = ['total' => 0, 'actions' => array_fill_keys(['allowed', 'blocked', 'quarantined', 'deferred'], 0), 'threats' => [], 'daily' => [], 'threat_daily' => []];
            foreach ($rows->where('direction', $direction) as $r) {
                $day = $r->day->toDateString();
                $dir['daily'][$day] = (array) $r->actions;
                if ($r->threats) {
                    $dir['threat_daily'][$day] = (array) $r->threats;
                }
                foreach ((array) $r->actions as $a => $n) {
                    $dir['actions'][$a] = ($dir['actions'][$a] ?? 0) + (int) $n;
                    $dir['total'] += (int) $n;
                }
                foreach ((array) $r->threats as $t => $n) {
                    $dir['threats'][$t] = ($dir['threats'][$t] ?? 0) + (int) $n;
                }
            }
            arsort($dir['threats']);
            $maxDays = max($maxDays, count($dir['daily']));
            $out[$direction] = $dir;
        }
        $out['count'] = max((int) ($stats['count'] ?? 0), $maxDays);

        return $out;
    }
}
