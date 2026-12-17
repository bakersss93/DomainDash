<?php

namespace App\Services\Barracuda;

/**
 * Reduces an EGD Get Statistics response ({"inbound": {"action:threat_type:reason": {ISO time: count}}}) to totals.
 * Only the "_total" reason of each action:threat_type is counted (it already includes every message action of that
 * threat type; summing the other reasons as well would count messages twice).
 */
final class EgdStatistics
{
    public const ACTIONS = ['allowed', 'blocked', 'quarantined', 'deferred'];

    /**
     * @param  array{period:string,count:int,inbound:array,outbound:array}  $raw
     * @return array{period:string,count:int,inbound:array,outbound:array}
     */
    public static function reduce(array $raw): array
    {
        return [
            'period' => (string) $raw['period'],
            'count' => (int) $raw['count'],
            'inbound' => self::direction((array) $raw['inbound']),
            'outbound' => self::direction((array) $raw['outbound']),
        ];
    }

    /** @return array{total:int,actions:array<string,int>,threats:array<string,int>,daily:array<string,array<string,int>>,threat_daily:array<string,array<string,int>>} */
    private static function direction(array $series): array
    {
        $actions = array_fill_keys(self::ACTIONS, 0);
        $threats = [];
        $threatDaily = [];
        $daily = [];
        $total = 0;

        foreach ($series as $key => $points) {
            $parts = explode(':', (string) $key);
            if (count($parts) !== 3 || $parts[2] !== '_total' || ! is_array($points)) {
                continue;
            }
            [$action, $threat] = $parts;
            if (! preg_match('/^[a-z_]{1,40}$/', $action) || ! preg_match('/^[a-z_]{1,40}$/', $threat)) {
                continue;
            }

            foreach ($points as $time => $count) {
                if (! is_numeric($count)) {
                    continue;
                }
                $n = (int) $count;
                $day = substr((string) $time, 0, 10);
                if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
                    continue;
                }
                $total += $n;
                $actions[$action] = ($actions[$action] ?? 0) + $n;
                if (in_array($action, ['blocked', 'quarantined'], true) && $threat !== 'none') {
                    $threats[$threat] = ($threats[$threat] ?? 0) + $n;
                    $threatDaily[$day][$threat] = ($threatDaily[$day][$threat] ?? 0) + $n;
                }
                $daily[$day][$action] = ($daily[$day][$action] ?? 0) + $n;
            }
        }

        ksort($daily);
        ksort($threatDaily);
        arsort($threats);

        return ['total' => $total, 'actions' => $actions, 'threats' => $threats, 'daily' => $daily, 'threat_daily' => $threatDaily];
    }
}
