<?php

namespace App\Support\Security;

use Illuminate\Support\Facades\URL;

/**
 * Host-header poisoning defence (B1).
 *
 * Password-reset / invitation / verification links are built from the request host. If a request is sent with a
 * forged `Host:` (or X-Forwarded-Host) header, the emailed link would point at the attacker's site. We therefore
 *  1. trust only the APP_URL host (see trustedHostPatterns(), wired into bootstrap/app.php), and
 *  2. force every generated URL onto APP_URL (see apply(), wired into AppServiceProvider::boot()).
 */
class UrlHardening
{
    /**
     * Regex patterns for Request::setTrustedHosts(): exactly the APP_URL host, no subdomains.
     *
     * @return list<string>
     */
    public static function trustedHostPatterns(): array
    {
        $host = parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($host) {
            return ['^' . preg_quote(strtolower($host), '/') . '$'];
        }

        // No usable APP_URL host: in production an empty list would trust every Host header. Fail closed.
        if (app()->environment('production')) {
            \Illuminate\Support\Facades\Log::critical('APP_URL has no host; refusing to run without a trusted host (Host-header poisoning defence).');

            throw new \RuntimeException('APP_URL must be set to a full URL (with host) in production.');
        }

        return [];
    }

    /**
     * Pin generated URLs to APP_URL, and to https when APP_URL is https OR the platform's own HTTPS is switched on
     * (Settings > HTTPS: "Force HTTPS" or an active, unexpired certificate). This keeps every absolute URL the app
     * hands out (password-reset links, SAML Entity ID / Reply URL, Microsoft redirect URIs) on https once HTTPS is
     * configured, even if APP_URL was left as http://.
     */
    public static function apply(): void
    {
        $url = self::rootUrl();

        if ($url === '') {
            return;
        }

        URL::forceRootUrl($url);

        if (str_starts_with($url, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /** APP_URL (no trailing slash), upgraded to https when HTTPS is configured. Empty when APP_URL has no host. */
    public static function rootUrl(): string
    {
        $url = rtrim((string) config('app.url'), '/');
        $parts = parse_url($url);

        if (! $url || empty($parts['host'])) {
            return '';
        }

        if (strtolower($parts['scheme'] ?? '') !== 'https' && self::platformHttpsConfigured()) {
            $url = 'https://' . substr($url, strlen(($parts['scheme'] ?? 'http') . '://'));
        }

        return $url;
    }

    /** True when an administrator has switched on HTTPS for the platform (forced, or a valid certificate is active). */
    public static function platformHttpsConfigured(): bool
    {
        if (\App\Services\Https\PlatformHttps::forceEnabled()) {
            return true;
        }

        try {
            return (bool) \Illuminate\Support\Facades\Cache::remember('platform_https.active_cert', 300,
                fn () => (new \App\Services\Https\PlatformHttps())->hasValidActiveCertificate());
        } catch (\Throwable) {
            return false; // table missing (pre-migration) or DB down: never block the app
        }
    }

    /** True when URLs the app generates right now are https (used to warn on SSO set-up pages). */
    public static function generatedUrlsAreHttps(): bool
    {
        return str_starts_with(url('/'), 'https://');
    }
}
