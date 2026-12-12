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
