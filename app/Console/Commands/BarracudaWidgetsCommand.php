<?php

namespace App\Console\Commands;

use App\Models\BarracudaReport;
use Illuminate\Console\Command;

/** Lists the report widgets Barracuda returns (names and column names only, never row values) so charts can be designed for the real data. */
class BarracudaWidgetsCommand extends Command
{
    protected $signature = 'barracuda:widgets {--json : Output JSON instead of a table}';

    protected $description = 'List the distinct Barracuda report widgets and their column names (no customer data)';

    public function handle(): int
    {
        $seen = [];
        foreach (BarracudaReport::query()->get(['report', 'date_range', 'widgets']) as $report) {
            foreach ((array) $report->widgets as $w) {
                $name = (string) ($w['name'] ?? '(unnamed)');
                $rows = (array) ($w['data'] ?? []);
                $first = is_array($rows[array_key_first($rows) ?? 0] ?? null) ? (array) $rows[array_key_first($rows)] : [];
                $key = $report->report.'|'.$name;
                $seen[$key] ??= ['report' => $report->report, 'widget' => $name, 'columns' => [], 'max_rows' => 0, 'seen' => 0];
                $seen[$key]['columns'] = array_values(array_unique(array_merge($seen[$key]['columns'], array_map('strval', array_keys($first)))));
                $seen[$key]['max_rows'] = max($seen[$key]['max_rows'], count($rows));
                $seen[$key]['seen']++;
            }
        }
        ksort($seen);
        $out = array_map(fn ($r) => $r + ['columns_text' => implode(', ', $r['columns'])], array_values($seen));

        if ($this->option('json')) {
            $this->line((string) json_encode(array_map(fn ($r) => array_diff_key($r, ['columns_text' => 1]), $out), JSON_PRETTY_PRINT));
        } else {
            $this->table(['Report', 'Widget', 'Columns', 'Max rows', 'Accounts'], array_map(fn ($r) => [$r['report'], $r['widget'], $r['columns_text'], $r['max_rows'], $r['seen']], $out));
        }

        return self::SUCCESS;
    }
}
