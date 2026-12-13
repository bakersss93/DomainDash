<?php

namespace App\Services\Barracuda;

/**
 * Presentation helpers for the client email statistics: turns the reduced EGD daily series into a stacked-bar
 * geometry and ranked bars. Delivered mail dwarfs everything else, so it is shown as a rate, not as a bar.
 */
final class EmailChart
{
    public const SERIES = ['blocked', 'quarantined', 'deferred'];

    /** Share of inbound mail that was stopped (blocked or quarantined), as a percentage with one decimal. */
    public static function stoppedRate(array $inbound): float
    {
        $total = (int) ($inbound['total'] ?? 0);
        if ($total <= 0) {
            return 0.0;
        }
        $stopped = (int) ($inbound['actions']['blocked'] ?? 0) + (int) ($inbound['actions']['quarantined'] ?? 0);

        return round($stopped / $total * 100, 1);
    }

    /**
     * @param  array<string,array<string,int>>  $daily  day => action => count
     * @return array{days:list<array{day:string,label:string,blocked:int,quarantined:int,deferred:int,total:int}>,max:int,ticks:list<int>}
     */
    public static function stacked(array $daily): array
    {
        $days = [];
        $max = 0;
        foreach ($daily as $day => $actions) {
            $row = ['day' => (string) $day, 'label' => date('j M', (int) strtotime((string) $day))];
            $sum = 0;
            foreach (self::SERIES as $s) {
                $row[$s] = max(0, (int) ($actions[$s] ?? 0));
                $sum += $row[$s];
            }
            $row['total'] = $sum;
            $max = max($max, $sum);
            $days[] = $row;
        }

        // Four equal intervals (matches the gridlines); round the top up to a tidy multiple of 4.
        $top = max(4, (int) (ceil(max(1, $max) / 4) * 4));
        $magnitude = 10 ** max(0, (int) floor(log10($top)) - 1);
        $top = (int) (ceil($top / (4 * $magnitude)) * 4 * $magnitude);
        $ticks = [];
        for ($i = 0; $i <= 4; $i++) {
            $ticks[] = (int) ($top * $i / 4);
        }

        return ['days' => $days, 'max' => $top, 'ticks' => $ticks];
    }

    /** @return list<array{label:string,value:int,pct:float}> */
    public static function ranked(array $counts, int $limit = 6): array
    {
        $counts = array_slice($counts, 0, $limit, true);
        $max = max(1, (int) max($counts ?: [0]));
        $out = [];
        foreach ($counts as $label => $n) {
            $out[] = ['label' => ucfirst(str_replace('_', ' ', (string) $label)), 'value' => (int) $n, 'pct' => round($n / $max * 100, 1)];
        }

        return $out;
    }
}
