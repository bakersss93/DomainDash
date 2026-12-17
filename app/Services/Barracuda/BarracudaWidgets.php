<?php

namespace App\Services\Barracuda;

/**
 * Report widgets (ValueReport / AiRiskReport) have no fixed schema in the OpenAPI document, so they are rendered
 * generically: a widget becomes a small table built from whatever scalar fields its data items carry.
 */
final class BarracudaWidgets
{
    public const MAX_ROWS = 25;
    public const MAX_COLUMNS = 8;

    /** Widgets that look like email statistics (names are matched, the shape is not assumed). */
    public static function emailWidgets(array $widgets): array
    {
        return array_values(array_filter($widgets, fn ($w) => is_array($w)
            && preg_match('/e-?mail|inbound|outbound|phish|spam|quarantin|malware|mailbox/i', (string) ($w['name'] ?? '')) === 1));
    }

    /** @return array{columns:list<string>,rows:list<list<string>>,truncated:bool} */
    public static function table(array $widget): array
    {
        $items = array_values((array) ($widget['data'] ?? []));
        $columns = [];
        $rows = [];

        foreach (array_slice($items, 0, self::MAX_ROWS) as $item) {
            $row = is_array($item) ? self::flatten($item) : ['Value' => self::scalar($item)];
            foreach (array_keys($row) as $c) {
                if (! in_array($c, $columns, true) && count($columns) < self::MAX_COLUMNS) {
                    $columns[] = $c;
                }
            }
            $rows[] = $row;
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = array_map(fn ($c) => (string) ($row[$c] ?? ''), $columns);
        }

        return ['columns' => $columns, 'rows' => $out, 'truncated' => count($items) > self::MAX_ROWS];
    }

    /**
     * Pick a presentation for a schema-less widget from the shape of its rows. Conservative: anything unclear stays a table.
     * kpi = one number; ranked = label + number rows; timeline = date + number rows; table = everything else.
     *
     * @return array{kind:string,value:?float,label:?string,items:list<array{label:string,value:float,pct:float}>,series:list<array{label:string,value:float}>,unit:?string}
     */
    public static function classify(array $widget): array
    {
        $base = ['kind' => 'table', 'value' => null, 'label' => null, 'items' => [], 'series' => [], 'unit' => null];
        $rows = array_values(array_filter((array) ($widget['data'] ?? []), fn ($r) => is_array($r) || is_numeric($r)));
        if ($rows === [] || count($rows) > 200) {
            return $base;
        }

        if (count($rows) === 1) {
            $one = $rows[0];
            if (is_numeric($one)) {
                return ['kind' => 'kpi', 'value' => (float) $one] + $base;
            }
            $nums = array_filter($one, 'is_numeric');
            $others = array_filter($one, fn ($v) => ! is_numeric($v) && ! is_array($v) && $v !== null && $v !== '');
            if (count($nums) === 1 && count($one) <= 3 && count($others) <= 1) {
                return ['kind' => 'kpi', 'value' => (float) reset($nums), 'label' => self::label((string) array_key_first($nums))] + $base;
            }

            return $base;
        }

        // Every row must be a flat map with the same one label column and one numeric column.
        $cols = null;
        foreach ($rows as $r) {
            if (! is_array($r)) {
                return $base;
            }
            $labelKeys = array_keys(array_filter($r, fn ($v) => is_string($v) && ! is_numeric($v)));
            $numKeys = array_keys(array_filter($r, fn ($v) => is_numeric($v)));
            if (count($labelKeys) !== 1 || count($numKeys) !== 1 || count($r) !== 2) {
                return $base;
            }
            $cols ??= [$labelKeys[0], $numKeys[0]];
            if ($cols !== [$labelKeys[0], $numKeys[0]]) {
                return $base;
            }
        }

        [$lk, $nk] = $cols;
        $pairs = array_map(fn ($r) => ['label' => (string) $r[$lk], 'value' => (float) $r[$nk]], $rows);
        $isDate = fn (string $l) => preg_match('/^\d{4}-\d{2}(-\d{2})?/', $l) === 1;
        $dates = count(array_filter($pairs, fn ($p) => $isDate($p['label'])));

        if ($dates === count($pairs) && count($pairs) >= 3) {
            usort($pairs, fn ($a, $b) => strcmp($a['label'], $b['label']));

            return ['kind' => 'timeline', 'series' => $pairs, 'label' => self::label($nk)] + $base;
        }
        if ($dates === 0 && min(array_column($pairs, 'value')) >= 0) {
            usort($pairs, fn ($a, $b) => $b['value'] <=> $a['value']);
            $pairs = array_slice($pairs, 0, 10);
            $max = max(1.0, max(array_column($pairs, 'value')));

            return ['kind' => 'ranked', 'items' => array_map(fn ($p) => $p + ['pct' => round($p['value'] / $max * 100, 1)], $pairs), 'label' => self::label($nk)] + $base;
        }

        return $base;
    }

    /**
     * An account-level user / mailbox / seat count, when a widget clearly carries one. Barracuda documents no such
     * field, so this is a best-effort reading and null is the normal answer.
     */
    public static function reportedQuantity(array $widgets): ?int
    {
        foreach ($widgets as $w) {
            if (! is_array($w) || preg_match('/\b(protected |licensed |total )?(users|mailboxes|seats|licen[cs]es)\b/i', (string) ($w['name'] ?? '')) !== 1) {
                continue;
            }
            $data = array_values((array) ($w['data'] ?? []));
            if (count($data) === 1) {
                $one = $data[0];
                if (is_numeric($one)) {
                    return (int) $one;
                }
                if (is_array($one)) {
                    foreach (['count', 'total', 'value', 'users', 'mailboxes', 'seats'] as $k) {
                        if (isset($one[$k]) && is_numeric($one[$k])) {
                            return (int) $one[$k];
                        }
                    }
                }
            }
        }

        return null;
    }

    private static function flatten(array $item, string $prefix = ''): array
    {
        $out = [];
        foreach ($item as $k => $v) {
            $name = $prefix.self::label((string) $k);
            if (is_array($v)) {
                if ($prefix === '' && count($v) <= 4) {
                    $out += self::flatten($v, $name.' ');
                } else {
                    $out[$name] = self::scalar(json_encode($v));
                }
            } else {
                $out[$name] = self::scalar($v);
            }
        }

        return $out;
    }

    private static function label(string $k): string
    {
        return ucfirst(trim(preg_replace('/(?<!^)[A-Z]/', ' $0', str_replace('_', ' ', $k)) ?? $k));
    }

    private static function scalar(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? 'Yes' : 'No';
        }
        if ($v === null) {
            return '';
        }

        return mb_substr(is_scalar($v) ? (string) $v : (string) json_encode($v), 0, 200);
    }
}
