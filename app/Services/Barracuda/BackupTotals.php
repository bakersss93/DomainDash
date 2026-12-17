<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaBackupTotal;

/** Reads the "Backups by source" and "Data size backed up" Value report widgets into per-platform totals for a date range. */
final class BackupTotals
{
    public const RANGES = ['LAST_7_DAYS' => 7, 'LAST_30_DAYS' => 30, 'LAST_90_DAYS' => 90];

    /** @return array{sources:array<string,int>,size:?int}|null  null when the report carries neither widget */
    public static function extract(array $widgets): ?array
    {
        $sources = null;
        $size = null;
        foreach ($widgets as $w) {
            $name = strtolower(trim((string) ($w['name'] ?? '')));
            $rows = array_values(array_filter((array) ($w['data'] ?? []), 'is_array'));
            if ($name === 'backups by source') {
                $sources = [];
                foreach ($rows as $r) {
                    $label = self::sourceLabel((string) ($r['source'] ?? ''));
                    if ($label !== '' && is_numeric($r['count'] ?? null)) {
                        $sources[$label] = ($sources[$label] ?? 0) + (int) $r['count'];
                    }
                }
                arsort($sources);
            } elseif ($name === 'data size backed up' && isset($rows[0]['count']) && is_numeric($rows[0]['count'])) {
                $size = max(0, (int) $rows[0]['count']);
            }
        }

        return $sources === null && $size === null ? null : ['sources' => $sources ?? [], 'size' => $size];
    }

    public static function save(BarracudaAccount $account, string $range, array $widgets): void
    {
        $t = self::extract($widgets);
        if ($t === null || ! isset(self::RANGES[$range])) {
            return;
        }
        BarracudaBackupTotal::query()->updateOrCreate(
            ['barracuda_account_id' => $account->id, 'range' => $range],
            ['sources' => $t['sources'], 'data_size' => $t['size'], 'synced_at' => now()],
        );
    }

    /** @return array<int,array{days:int,sources:array<string,int>,total:int,size:?int,synced_at:mixed}> keyed by days */
    public static function forAccount(BarracudaAccount $account): array
    {
        $out = [];
        foreach (BarracudaBackupTotal::query()->where('barracuda_account_id', $account->id)->get() as $r) {
            $days = self::RANGES[$r->range] ?? null;
            if ($days === null) {
                continue;
            }
            $sources = (array) $r->sources;
            $out[$days] = ['days' => $days, 'sources' => $sources, 'total' => array_sum($sources), 'size' => $r->data_size, 'synced_at' => $r->synced_at];
        }
        ksort($out);

        return $out;
    }

    public static function sourceLabel(string $raw): string
    {
        $raw = trim($raw);
        $known = ['exchange' => 'Email (Exchange)', 'onedrive' => 'OneDrive', 'sharepoint' => 'SharePoint', 'teams' => 'Teams', 'entra' => 'Entra ID', 'entraid' => 'Entra ID', 'azuread' => 'Entra ID'];
        $key = strtolower(preg_replace('/[^a-z]/i', '', $raw) ?? '');

        return $known[$key] ?? mb_substr(ucfirst(str_replace(['_', '-'], ' ', $raw)), 0, 60);
    }

    public static function bytes(?int $n): string
    {
        if ($n === null) {
            return '—';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i = 0;
        $v = (float) $n;
        while ($v >= 1024 && $i < count($units) - 1) {
            $v /= 1024;
            $i++;
        }

        return number_format($v, $i === 0 ? 0 : 1).' '.$units[$i];
    }
}
