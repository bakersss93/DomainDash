<?php

namespace App\Services\Ip2whois;

use App\Models\Setting;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class Ip2whoisClient
{
    protected string $baseUrl = 'https://api.ip2whois.com/v2';
    protected ?string $apiKey;

    public function __construct()
    {
        $cfg = Setting::get('ip2whois', []);
        $this->apiKey = $cfg['api_key'] ?? null;
    }

    /**
     * Lookup WHOIS details for a domain
     */
    public function lookup(string $domain): array
    {
        // Switched off in Settings > IP2WHOIS: no request, callers fall back to what they already have.
        if (! \App\Support\Integrations\Integrations::enabled(\App\Support\Integrations\Integrations::IP2WHOIS)) {
            return ['success' => false, 'skipped' => true, 'error' => \App\Support\Integrations\Integrations::skippedMessage(\App\Support\Integrations\Integrations::IP2WHOIS)];
        }

        if (!$this->apiKey) {
            return ['success' => false, 'error' => 'IP2WHOIS API key is not configured'];
        }

        try {
            $resp = Http::withMiddleware(app(\App\Services\Monitoring\IntegrationRequestLogger::class)->middleware('ip2whois'))->get($this->baseUrl, [
                'key' => $this->apiKey,
                'domain' => $domain,
                'format' => 'json',
            ]);

            if (!$resp->successful()) {
                $body = $resp->json();
                $error = $body['error']['error_message']
                    ?? $body['error_message']
                    ?? $resp->body();
                $code = $body['error']['error_code']
                    ?? $body['error_code']
                    ?? null;

                $payload = [
                    'domain' => $domain,
                    'status' => $resp->status(),
                    'error' => $error,
                    'code' => $code,
                ];

                // Common "no data" response (404 / code 10006) should be treated as a soft miss
                if ($resp->status() === 404 || (int) $code === 10006) {
                    Log::info('IP2WHOIS lookup returned no data', $payload);
                    return [
                        'success' => false,
                        'error' => $error,
                        'code' => $code,
                        'not_found' => true,
                    ];
                }

                Log::warning('IP2WHOIS lookup failed', $payload);
                return ['success' => false, 'error' => $error, 'code' => $code];
            }

            $data = $resp->json();

            return [
                'success' => true,
                'data' => $data,
            ];
        } catch (\Exception $e) {
            Log::error('IP2WHOIS lookup error: ' . $e->getMessage(), [
                'domain' => $domain,
            ]);

            return ['success' => false, 'error' => $e->getMessage()];
        }
    }
}
