<?php

namespace Tests\Feature\Security;

use App\Services\Integrations\IntegrationApiException;
use App\Services\Integrations\IntegrationHttp;
use App\Services\Saml\MetadataImporter;
use App\Support\Security\OutboundGuard;
use App\Support\Security\UnsafeDestinationException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutboundGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['integrations.http.guard_destinations' => true]);
        OutboundGuard::flush();
        OutboundGuard::$resolver = fn (string $h) => match ($h) {
            'halo.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
            'rebound.example.com' => ['10.0.0.5'],
            'mixed.example.com' => ['93.184.216.34', '169.254.169.254'],
            default => [],
        };
    }

    protected function tearDown(): void
    {
        OutboundGuard::$resolver = null;
        OutboundGuard::flush();
        parent::tearDown();
    }

    /** Runs the middleware around a stub handler and returns [options seen by the handler|null, exception|null]. */
    private function through(string $url): array
    {
        $seen = null;
        $handler = function ($req, array $opts) use (&$seen) {
            $seen = $opts;

            return \GuzzleHttp\Promise\Create::promiseFor(new \GuzzleHttp\Psr7\Response(200));
        };
        try {
            OutboundGuard::middleware()($handler)(new Request('GET', $url), [])->wait();
        } catch (UnsafeDestinationException $e) {
            return [null, $e];
        }

        return [$seen, null];
    }

    public function test_public_host_is_allowed_and_the_connection_is_pinned_to_the_vetted_addresses(): void
    {
        [$opts, $e] = $this->through('https://halo.example.com/api/Client');
        $this->assertNull($e);
        $this->assertSame(['halo.example.com:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'], $opts['curl'][CURLOPT_RESOLVE]);

        [$opts] = $this->through('https://halo.example.com:8443/x');
        $this->assertSame(['halo.example.com:8443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946'], $opts['curl'][CURLOPT_RESOLVE]);
    }

    public function test_a_name_that_now_resolves_to_a_private_address_is_refused(): void
    {
        [$opts, $e] = $this->through('https://rebound.example.com/');
        $this->assertNull($opts);
        $this->assertStringContainsString('private or reserved', $e->getMessage());
    }

    public function test_one_private_address_among_public_ones_is_enough_to_refuse(): void
    {
        $this->assertInstanceOf(UnsafeDestinationException::class, $this->through('https://mixed.example.com/')[1]);
    }

    public function test_unresolvable_names_fail_closed(): void
    {
        $this->assertStringContainsString('does not resolve', $this->through('https://nope.example.com/')[1]->getMessage());
    }

    public function test_ip_literals_loopback_names_and_plain_http_are_refused(): void
    {
        foreach (['https://127.0.0.1/', 'https://10.1.2.3/', 'https://169.254.169.254/latest/meta-data', 'https://[::1]/', 'https://localhost/', 'https://db.internal/', 'http://halo.example.com/'] as $url) {
            $this->assertInstanceOf(UnsafeDestinationException::class, $this->through($url)[1], $url);
        }
        $this->assertNull($this->through('https://93.184.216.35/')[1]);   // public literal: allowed, nothing to pin
    }

    public function test_disabled_guard_passes_requests_through(): void
    {
        config(['integrations.http.guard_destinations' => false]);
        [$opts, $e] = $this->through('https://rebound.example.com/');
        $this->assertNull($e);
        $this->assertArrayNotHasKey('curl', $opts);
    }

    public function test_integration_http_refuses_a_rebound_host_without_retrying(): void
    {
        $reached = 0;
        Http::fake(function () use (&$reached) {
            $reached++;

            return Http::response(['ok' => true]);
        });
        $calls = 0;

        try {
            IntegrationHttp::send('halo', 'GET', 'https://rebound.example.com/api/x', function () use (&$calls) {
                $calls++;

                return IntegrationHttp::pending('', [], null)->get('https://rebound.example.com/api/x');
            }, true);
            $this->fail('Expected the request to be refused.');
        } catch (IntegrationApiException $e) {
            $this->assertSame(1, $calls, 'A refused destination must not be retried');
            $this->assertFalse($e->retryable);
            $this->assertStringContainsString('private or reserved', $e->getMessage());
        }
        $this->assertSame(0, $reached, 'The request must not reach the network');
    }

    public function test_saml_metadata_fetch_goes_through_the_guard(): void
    {
        $reached = 0;
        Http::fake(function () use (&$reached) {
            $reached++;

            return Http::response('<xml/>');
        });

        try {
            app(MetadataImporter::class)->fromUrl('https://rebound.example.com/metadata.xml');
            $this->fail('Expected the fetch to be refused.');
        } catch (\App\Services\Saml\SamlException $e) {
            $this->assertSame('The metadata URL could not be fetched.', $e->getMessage());
        }
        $this->assertSame(0, $reached);
    }
}
