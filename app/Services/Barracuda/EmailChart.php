<?php

namespace App\Services\Barracuda;

/**
 * Presentation helpers for the client email statistics: turns the reduced EGD daily series into a stacked-bar
 * geometry and ranked bars. Delivered mail dwarfs everything else, so it is shown as a rate, not as a bar.
 */
final class EmailChart
{
    public const SERIES = ['blocked', 'quarantined', 'deferred'];
    public const RANGES = [7, 14, 30, 60, 90];

    /** The requested range if it is offered and the data covers it, otherwise the longest offered range the data covers. */
    public static function range(mixed $requested, int $available): int
    {
        $offered = array_values(array_filter(self::RANGES, fn (int $r) => $r <= max($available, self::RANGES[0])));
        $r = (int) $requested;

        return in_array($r, $offered, true) ? $r : (in_array(30, $offered, true) ? 30 : (int) end($offered));
    }

    /**
     * Narrow one direction of the reduced statistics to its most recent $days days, recomputing totals from the daily
     * series. threats_exact is false for data synced before per-day threats were kept (the full period is shown then).
     *
     * @return array{total:int,actions:array<string,int>,threats:array<string,int>,daily:array<string,array<string,int>>,threats_exact:bool}
     */
    public static function window(array $dir, int $days): array
    {
        $daily = array_slice((array) ($dir['daily'] ?? []), -$days, null, true);
        $actions = array_fill_keys(['allowed', 'blocked', 'quarantined', 'deferred'], 0);
        $total = 0;
        foreach ($daily as $counts) {
            foreach ($counts as $a => $n) {
                $actions[$a] = ($actions[$a] ?? 0) + (int) $n;
                $total += (int) $n;
            }
        }

        $exact = isset($dir['threat_daily']);
        $threats = [];
        if ($exact) {
            foreach (array_intersect_key((array) $dir['threat_daily'], $daily) as $day) {
                foreach ($day as $t => $n) {
                    $threats[$t] = ($threats[$t] ?? 0) + (int) $n;
                }
            }
            arsort($threats);
        } else {
            $threats = (array) ($dir['threats'] ?? []);
        }

        return ['total' => $total, 'actions' => $actions, 'threats' => $threats, 'daily' => $daily, 'threats_exact' => $exact];
    }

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
     * @return array{days:list<array{day:string,label:string,total:int}>,max:int,ticks:list<int>}
     */
    public static function stacked(array $daily, ?array $series = null): array
    {
        $series ??= self::SERIES;
        $days = [];
        $max = 0;
        foreach ($daily as $day => $actions) {
            $row = ['day' => (string) $day, 'label' => date('j M', (int) strtotime((string) $day))];
            $sum = 0;
            foreach ($series as $s) {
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

    /** The window of the same length immediately before the current one, or null when the data does not reach that far back. */
    public static function previous(array $dir, int $days): ?array
    {
        $all = (array) ($dir['daily'] ?? []);
        if (count($all) < $days * 2) {
            return null;
        }
        $prev = array_slice($all, -$days * 2, $days, true);

        $actions = array_fill_keys(['allowed', 'blocked', 'quarantined', 'deferred'], 0);
        $total = 0;
        foreach ($prev as $counts) {
            foreach ($counts as $a => $n) {
                $actions[$a] = ($actions[$a] ?? 0) + (int) $n;
                $total += (int) $n;
            }
        }

        return ['total' => $total, 'actions' => $actions, 'daily' => $prev];
    }

    /** @return array{pct:?float,dir:string}|null  change versus the previous period; null when there is nothing to compare with */
    public static function delta(float|int $current, float|int|null $previous): ?array
    {
        if ($previous === null || $previous <= 0) {
            return null;
        }
        $pct = round(($current - $previous) / $previous * 100, 1);

        return ['pct' => $pct, 'dir' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat')];
    }

    /** SVG polyline points for a sparkline inside a width x height box (empty string for fewer than two points). */
    public static function sparkPoints(array $values, int $width = 96, int $height = 24): string
    {
        $values = array_values(array_map('floatval', $values));
        $n = count($values);
        if ($n < 2) {
            return '';
        }
        $max = max($values);
        $min = min($values);
        $span = max(1e-9, $max - $min);
        $pts = [];
        foreach ($values as $i => $v) {
            $pts[] = round($i / ($n - 1) * $width, 1).','.round(($height - 2) - ($v - $min) / $span * ($height - 4) + 1, 1);
        }

        return implode(' ', $pts);
    }

    /** One value per day for a sparkline: 'total', 'allowed', 'stopped' (blocked + quarantined), or an action name. */
    public static function dailySeries(array $daily, string $kind): array
    {
        return array_values(array_map(function ($c) use ($kind) {
            return match ($kind) {
                'total' => array_sum(array_map('intval', $c)),
                'stopped' => (int) ($c['blocked'] ?? 0) + (int) ($c['quarantined'] ?? 0),
                default => (int) ($c[$kind] ?? 0),
            };
        }, $daily));
    }
}
