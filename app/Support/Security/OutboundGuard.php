<?php

namespace App\Support\Security;

use Closure;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;

/**
 * Request-time SSRF guard for HTTP calls to admin-configurable hosts (HaloPSA, IT Glue, SAML metadata).
 *
 * SafeExternalUrl only checks a URL when it is saved, and a hostname can later start resolving to an internal
 * address (DNS rebinding, or a record that was edited after saving). This Guzzle middleware runs for every request:
 *
 *  1. the scheme must be https;
 *  2. the host must not be localhost / .local / .internal, and must resolve (fail closed) only to public addresses;
 *  3. the connection is pinned to exactly those addresses with CURLOPT_RESOLVE, so cURL cannot do a second,
 *     different DNS lookup between the check and the connect.
 *
 * Redirects are already disabled by the callers. Lookups are cached per process for a short time; the cached
 * addresses are the ones pinned, so the cache cannot widen what is allowed.
 */
final class OutboundGuard
{
    private const CACHE_SECONDS = 60;

    /** Test seam: fn(string $host): list<string> */
    public static ?Closure $resolver = null;

    /** @var array<string,array{0:int,1:list<string>}> */
    private static array $cache = [];

    public static function enabled(): bool
    {
        return (bool) config('integrations.http.guard_destinations', true);
    }

    /** Guzzle middleware: pass to PendingRequest::withMiddleware(). */
    public static function middleware(): callable
    {
        return static fn (callable $handler) => static function (RequestInterface $request, array $options) use ($handler) {
            if (! self::enabled()) {
                return $handler($request, $options);
            }

            try {
                $addresses = self::vet($request);
            } catch (UnsafeDestinationException $e) {
                return Create::rejectionFor($e);
            }

            if ($addresses !== []) {   // a literal IP needs no pinning
                $uri = $request->getUri();
                $port = $uri->getPort() ?? 443;
                $options['curl'][CURLOPT_RESOLVE] = array_merge(
                    (array) ($options['curl'][CURLOPT_RESOLVE] ?? []),
                    [$uri->getHost().':'.$port.':'.implode(',', $addresses)],
                );
            }

            return $handler($request, $options);
        };
    }

    /**
     * @return list<string> addresses to pin (empty for an IP literal)
     *
     * @throws UnsafeDestinationException
     */
    public static function vet(RequestInterface $request): array
    {
        $uri = $request->getUri();
        $host = strtolower(trim($uri->getHost(), '[]'));

        if (strtolower($uri->getScheme()) !== 'https') {
            throw new UnsafeDestinationException($host, 'only https is allowed', $request);
        }
        if ($host === '') {
            throw new UnsafeDestinationException($host, 'the URL has no host', $request);
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            if (! PublicNetwork::isPublic($host)) {
                throw new UnsafeDestinationException($host, 'it is a private or reserved address', $request);
            }

            return [];
        }

        if ($host === 'localhost' || preg_match('/\.(localhost|local|internal)$/', $host)) {
            throw new UnsafeDestinationException($host, 'it is a private or reserved name', $request);
        }

        $addresses = self::resolve($host);
        if ($addresses === []) {
            throw new UnsafeDestinationException($host, 'the name does not resolve', $request);
        }
        foreach ($addresses as $ip) {
            if (! PublicNetwork::isPublic($ip)) {
                throw new UnsafeDestinationException($host, 'it resolves to a private or reserved address', $request);
            }
        }

        return $addresses;
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        $hit = self::$cache[$host] ?? null;
        if ($hit !== null && $hit[0] > time()) {
            return $hit[1];
        }

        $ips = array_values(array_unique(self::$resolver ? (self::$resolver)($host) : PublicNetwork::addressesFor($host)));
        self::$cache[$host] = [time() + self::CACHE_SECONDS, $ips];

        return $ips;
    }

    public static function flush(): void
    {
        self::$cache = [];
    }
}
