<?php

namespace App\Services\Barracuda;

/**
 * Every URL that is sent a credential, or shown to a customer as a link, must be https on a *.barracudanetworks.com
 * host. Anything else (another vendor, an IP address, user-info tricks such as barracudanetworks.com@evil.example,
 * lookalikes such as evilbarracudanetworks.com) is refused.
 */
final class BarracudaUrl
{
    public const SUFFIX = '.barracudanetworks.com';

    /** https, host ends with .barracudanetworks.com, default port, no credentials. */
    public static function isBarracuda(?string $url): bool
    {
        if (! is_string($url) || $url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            return false;
        }
        $p = parse_url($url);
        if (! is_array($p) || strtolower((string) ($p['scheme'] ?? '')) !== 'https') {
            return false;
        }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || ! str_ends_with($host, self::SUFFIX) || strlen($host) <= strlen(self::SUFFIX)) {
            return false;
        }
        if (! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) || str_contains($host, '..')) {
            return false;
        }
        if (isset($p['user']) || isset($p['pass']) || (isset($p['port']) && (int) $p['port'] !== 443)) {
            return false;
        }

        return true;
    }

    /** A base / endpoint URL for API calls: Barracuda host and no path, query or fragment. */
    public static function isApiRoot(?string $url): bool
    {
        if (! self::isBarracuda($url)) {
            return false;
        }
        $p = parse_url((string) $url);

        return in_array($p['path'] ?? '', ['', '/'], true) && ! isset($p['query']) && ! isset($p['fragment']);
    }

    /** A token endpoint: Barracuda host and no query or fragment (a path is expected, e.g. /token). */
    public static function isTokenUrl(?string $url): bool
    {
        if (! self::isBarracuda($url)) {
            return false;
        }
        $p = parse_url((string) $url);

        return ! isset($p['query']) && ! isset($p['fragment']);
    }

    /** The URL when it is safe to link to, otherwise null (alert deepLinkUrl, portal URL). */
    public static function safeLink(?string $url): ?string
    {
        return self::isBarracuda($url) ? $url : null;
    }
}
