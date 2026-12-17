<?php

namespace App\Services\Barracuda;

use Illuminate\Support\Collection;

/**
 * Splits a client's Barracuda page into tabs by product type (email security, cloud-to-cloud backup, other) so each
 * product's statistics and report widgets sit together. Report widgets have no fixed schema, so they are sorted by
 * their name; a tab only appears when the client has that kind of product or there is data for it.
 */
final class BarracudaTabs
{
    public const OVERVIEW = 'overview';
    public const EMAIL = 'email';
    public const BACKUP = 'backup';
    public const OTHER = 'other';
    public const BILLING = 'billing';
    public const REQUESTS = 'requests';

    private const BACKUP_PATTERN = '/back-?up|c2c|cloud.to.cloud|restor|recover|retention/i';

    public static function isBackupWidget(array $widget): bool
    {
        return preg_match(self::BACKUP_PATTERN, (string) ($widget['name'] ?? '')) === 1;
    }

    /**
     * Report widgets grouped by tab. Each group is a list of ['report' => BarracudaReport, 'widgets' => list].
     *
     * @return array{email:list<array>,backup:list<array>,other:list<array>}
     */
    public static function partition(Collection $reports): array
    {
        $out = [self::EMAIL => [], self::BACKUP => [], self::OTHER => []];
        foreach ($reports as $report) {
            $buckets = [self::EMAIL => [], self::BACKUP => [], self::OTHER => []];
            foreach ((array) $report->widgets as $w) {
                if (! is_array($w)) {
                    continue;
                }
                $key = BarracudaWidgets::emailWidgets([$w]) !== [] ? self::EMAIL : (self::isBackupWidget($w) ? self::BACKUP : self::OTHER);
                $buckets[$key][] = $w;
            }
            foreach ($buckets as $key => $widgets) {
                if ($widgets !== []) {
                    $out[$key][] = ['report' => $report, 'widgets' => $widgets];
                }
            }
        }

        return $out;
    }

    /**
     * Tabs to show, in order: key => label. Overview is always first.
     *
     * @param  array  $data      BarracudaOverview::client()
     * @param  array  $options   stats (bool, may see statistics), reports (bool), billing (bool), requests (bool)
     * @return array<string,string>
     */
    public static function available(array $data, array $options = []): array
    {
        $products = collect($data['products'] ?? []);
        $groups = self::partition(collect($data['reports'] ?? []));
        $stats = $options['stats'] ?? true;
        $reports = $options['reports'] ?? true;

        $hasEmail = $products->contains(fn ($p) => $p->category === 'EmailProtection') || ! empty($data['email']);
        $hasBackup = $products->contains(fn ($p) => $p->category === 'DataProtection' || $p->product === 'CCB');

        $tabs = [self::OVERVIEW => 'Overview'];
        if ($stats && ($hasEmail || ($reports && $groups[self::EMAIL] !== []))) {
            $tabs[self::EMAIL] = 'Email security';
        }
        if ($reports && ($hasBackup || $groups[self::BACKUP] !== [])) {
            $tabs[self::BACKUP] = 'Cloud-to-cloud backup';
        }
        if ($reports && $groups[self::OTHER] !== []) {
            $tabs[self::OTHER] = 'Other reports';
        }
        if ($options['billing'] ?? false) {
            $tabs[self::BILLING] = 'HaloPSA billing';
        }
        if ($options['requests'] ?? true) {
            $tabs[self::REQUESTS] = 'Requests';
        }

        return $tabs;
    }

    public static function current(?string $requested, array $tabs): string
    {
        return $requested !== null && array_key_exists($requested, $tabs) ? $requested : self::OVERVIEW;
    }
}
