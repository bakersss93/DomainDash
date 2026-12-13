<?php

namespace App\Services\Barracuda;

use App\Models\Setting;

/**
 * Barracuda connection settings (encrypted `barracuda` setting; secrets never leave the server, forms only see the
 * "********" placeholder).
 *
 *  - BarracudaONE (partner credential): client ID + secret + parent account ID. Fixed host data.barracudanetworks.com.
 *  - Optional Email Gateway Defense API (beta): region US / UK / Other (Other = admin supplied https *.barracudanetworks.com URLs).
 *  - Portal URL for end-user quarantine (deep link), the ticket category used by request buttons and which request
 *    types customers may use.
 */
class BarracudaSettings
{
    public const KEY = 'barracuda';

    /** Verified in Barracuda Campus ("Email Gateway Defense User Interface User Guide", "Quarantine Notifications"). */
    public const SUGGESTED_PORTAL_URL = 'https://au.ess.barracudanetworks.com/';

    public const DEFAULT_TICKET_CATEGORY = 'Email security';

    public const REQUEST_TYPES = ['release', 'report-suspicious', 'allowblock', 'policy'];

    public const EGD_REGIONS = ['us', 'uk', 'other'];

    /** Region => [API base URL, token URL]. From Barracuda Campus (EGD API: Getting Started / Obtaining an Access Token). */
    public const EGD_ENDPOINTS = [
        'us' => ['https://api.barracudanetworks.com', 'https://login.bts.barracudanetworks.com/token'],
        'uk' => ['https://uk.api.barracudanetworks.com', 'https://uk.login.bts.barracudanetworks.com/token'],
    ];

    public static function all(): array
    {
        $stored = (array) Setting::get(self::KEY, []);

        return array_replace_recursive([
            'client_id' => '',
            'client_secret' => '',
            'parent_account_id' => '',
            'portal_url' => self::SUGGESTED_PORTAL_URL,
            'ticket_category' => self::DEFAULT_TICKET_CATEGORY,
            'requests' => array_fill_keys(self::REQUEST_TYPES, true),
            'egd' => [
                'enabled' => false,
                'region' => 'us',
                'api_base_url' => '',
                'egd_auth_url' => '',
                'client_id' => '',
                'client_secret' => '',
            ],
        ], $stored);
    }

    public static function clientId(): string
    {
        return trim((string) self::all()['client_id']);
    }

    public static function clientSecret(): string
    {
        return (string) self::all()['client_secret'];
    }

    public static function parentAccountId(): string
    {
        return trim((string) self::all()['parent_account_id']);
    }

    public static function isAccountId(string $value): bool
    {
        return (bool) preg_match('/^[1-9][0-9]{0,17}$/', $value);
    }

    public static function configured(): bool
    {
        return self::clientId() !== '' && self::clientSecret() !== '' && self::isAccountId(self::parentAccountId());
    }

    /** Configured portal URL when it is a valid Barracuda https URL, otherwise null (the link is then not shown). */
    public static function portalUrl(): ?string
    {
        return BarracudaUrl::safeLink(trim((string) self::all()['portal_url']) ?: null);
    }

    public static function ticketCategory(): string
    {
        $c = trim((string) self::all()['ticket_category']);

        return $c !== '' ? mb_substr($c, 0, 120) : self::DEFAULT_TICKET_CATEGORY;
    }

    public static function requestEnabled(string $type): bool
    {
        return in_array($type, self::REQUEST_TYPES, true)
            && filter_var(self::all()['requests'][$type] ?? false, FILTER_VALIDATE_BOOL);
    }

    // ---- Email Gateway Defense API (beta) ---------------------------------------------------------------------

    public static function egd(): array
    {
        return self::all()['egd'];
    }

    public static function egdRegion(): string
    {
        $r = (string) self::egd()['region'];

        return in_array($r, self::EGD_REGIONS, true) ? $r : 'us';
    }

    public static function egdApiBase(): ?string
    {
        $e = self::egd();
        $url = self::egdRegion() === 'other' ? rtrim(trim((string) $e['api_base_url']), '/') : self::EGD_ENDPOINTS[self::egdRegion()][0];

        return BarracudaUrl::isApiRoot($url) ? $url : null;
    }

    public static function egdAuthUrl(): ?string
    {
        $e = self::egd();
        $url = self::egdRegion() === 'other' ? trim((string) $e['egd_auth_url']) : self::EGD_ENDPOINTS[self::egdRegion()][1];

        return BarracudaUrl::isTokenUrl($url) ? $url : null;
    }

    public static function egdConfigured(): bool
    {
        $e = self::egd();

        return filter_var($e['enabled'], FILTER_VALIDATE_BOOL)
            && trim((string) $e['client_id']) !== '' && (string) $e['client_secret'] !== ''
            && self::egdApiBase() !== null && self::egdAuthUrl() !== null;
    }
}
