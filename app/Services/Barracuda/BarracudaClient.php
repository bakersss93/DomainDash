<?php

namespace App\Services\Barracuda;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only client for the BarracudaONE API (OpenAPI 3.0.4, https://data.barracudanetworks.com/b1).
 *
 *  - fixed host only; redirects are never followed; timeouts on every call;
 *  - OAuth 2.0 client credentials, credentials in the request body (client_secret_post; HTTP Basic is not supported),
 *    scope read:barracuda_one; EVERY request, the token request included, carries a User-Agent header (Barracuda requires it);
 *  - the access token (valid up to 1 hour) is cached encrypted until shortly before it expires;
 *  - account IDs are validated as integers before they reach a URL; errors are sanitised (no secret, no token, no
 *    raw response body); the deprecated /beta/alerts endpoint is not used.
 *
 * Endpoints (spec 2026.12): GET /v1/accounts/{parentAccountId}/child-accounts, GET /v1/product-state/{accountId},
 * GET /v1/alerts (cursor paged), GET /v1/reports/report-data.
 */
class BarracudaClient
{
    use RetriesTransientFailures;

    public const HOST = 'data.barracudanetworks.com';
    public const BASE = 'https://data.barracudanetworks.com/b1';

    /** Barracuda requires a User-Agent that identifies the application on every request, the token call included. */
    public static function userAgent(): string
    {
        $slug = \Illuminate\Support\Str::slug((string) config('app.name', ''));

        return ($slug !== '' ? $slug : 'portal').'-DomainDash/1.0';
    }
    public const MAX_ALERT_PAGES = 20;
    public const MAX_ALERTS = 1000;

    public const ALERT_RANGES = ['LAST_24_HOURS', 'LAST_3_DAYS', 'LAST_7_DAYS', 'LAST_30_DAYS', 'ALL_TIME'];
    public const REPORTS = ['ValueReport', 'AiRiskReport'];
    public const REPORT_RANGES = ['LAST_7_DAYS', 'LAST_30_DAYS', 'LAST_90_DAYS', 'LAST_6_MONTHS'];

    /** @return list<array{id:string,name:string}> */
    public function childAccounts(?string $parentId = null): array
    {
        $parentId ??= BarracudaSettings::parentAccountId();
        $this->assertAccountId($parentId);

        $out = [];
        foreach ((array) $this->getJson('/v1/accounts/'.$parentId.'/child-accounts') as $a) {
            if (! is_array($a)) {
                continue;
            }
            $id = (string) ($a['id'] ?? '');
            if (! BarracudaSettings::isAccountId($id)) {
                continue;
            }
            $name = $this->text($a['name'] ?? null);
            $out[$id] = ['id' => $id, 'name' => $name ?? 'Account '.$id];
        }

        return array_values($out);
    }

    /**
     * @return list<array{product:string,category:?string,state:string,is_trial:bool,serial:?string,last_updated:?string}>
     */
    public function productState(string $accountId): array
    {
        $this->assertAccountId($accountId);

        $out = [];
        foreach ((array) $this->getJson('/v1/product-state/'.$accountId) as $p) {
            if (! is_array($p)) {
                continue;
            }
            $out[] = [
                'product' => $this->code($p['productName'] ?? null) ?? 'Unknown',
                'category' => $this->code($p['productCategory'] ?? null),
                'state' => $this->code($p['productState'] ?? null) ?? 'Unknown',
                'is_trial' => (bool) ($p['isTrial'] ?? false),
                'serial' => $this->text($p['serial'] ?? null, 100),
                'last_updated' => $this->date($p['lastUpdated'] ?? null),
            ];
        }

        return $out;
    }

    /**
     * Open alerts of one account, following the cursor until the end (bounded).
     *
     * @return list<array{time:?string,type:?string,severity:string,category:?string,status:?string,description:?string,source:?string,link:?string}>
     */
    public function alerts(string $accountId, string $range = 'LAST_30_DAYS'): array
    {
        $this->assertAccountId($accountId);
        if (! in_array($range, self::ALERT_RANGES, true)) {
            throw new BarracudaException('Unsupported alert date range.', 'bad_request');
        }

        $out = [];
        $cursor = null;
        for ($page = 0; $page < self::MAX_ALERT_PAGES; $page++) {
            $query = ['accountId' => $accountId, 'relativeDateRange' => $range];
            if ($cursor !== null) {
                $query['afterCursor'] = $cursor;
            }
            $json = (array) $this->getJson('/v1/alerts', $query);

            foreach ((array) ($json['alerts'] ?? []) as $a) {
                if (is_array($a)) {
                    $out[] = [
                        'time' => $this->date($a['alertTime'] ?? null),
                        'type' => $this->code($a['alertType'] ?? null),
                        'severity' => $this->code($a['alertSeverity'] ?? null) ?? 'Unknown',
                        'category' => $this->code($a['alertCategory'] ?? null),
                        'status' => $this->text($a['alertStatus'] ?? null, 100),
                        'description' => $this->text($a['description'] ?? null, 1000),
                        'source' => $this->text($a['alertSource'] ?? null, 200),
                        // Only a Barracuda https link is ever kept (it becomes a link in the UI).
                        'link' => BarracudaUrl::safeLink($this->text($a['deepLinkUrl'] ?? null, 2000)),
                    ];
                }
                if (count($out) >= self::MAX_ALERTS) {
                    return $out;
                }
            }

            $next = $json['endCursor'] ?? null;
            if (! ($json['hasNextPage'] ?? false) || ! is_string($next) || $next === '' || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        return $out;
    }

    /** @return array{title:?string,widgets:list<array{name:string,data:array}>} */
    public function reportData(string $accountId, string $report, string $range = 'LAST_30_DAYS'): array
    {
        $this->assertAccountId($accountId);
        if (! in_array($report, self::REPORTS, true) || ! in_array($range, self::REPORT_RANGES, true)) {
            throw new BarracudaException('Unsupported report or date range.', 'bad_request');
        }

        $json = (array) $this->getJson('/v1/reports/report-data', ['accountId' => $accountId, 'report' => $report, 'relativeDateRange' => $range]);
        $widgets = [];
        foreach ((array) ($json['widgetsData'] ?? []) as $w) {
            if (! is_array($w)) {
                continue;
            }
            $data = is_array($w['data'] ?? null) ? array_slice($w['data'], 0, 200) : [];
            $widgets[] = ['name' => $this->text($w['widgetName'] ?? null, 200) ?? 'Widget', 'data' => $data];
        }

        return ['title' => $this->text($json['reportTitle'] ?? null, 200), 'widgets' => $widgets];
    }

    /** Cheap connection check: a fresh token and the child account list. @return array{ok:true,accounts:int} */
    public function test(): array
    {
        $this->token(true);

        return ['ok' => true, 'accounts' => count($this->childAccounts())];
    }

    // ------------------------------------------------------------------------------------------------------------

    private function getJson(string $path, array $query = [], bool $retryAuth = true): mixed
    {
        $token = $this->token();

        try {
            $response = Http::withHeaders(['User-Agent' => self::userAgent()])->withToken($token)->withoutRedirecting()
                ->connectTimeout(10)->timeout(30)->retry(...$this->retryPolicy())->acceptJson()->get(self::BASE.$path, $query);
        } catch (Throwable $e) {
            throw new BarracudaException('Barracuda could not be reached ('.class_basename($e).').', 'unreachable');
        }

        if ($response->status() === 401 && $retryAuth) {
            $this->forgetToken();

            return $this->getJson($path, $query, false);
        }
        if ($response->redirect()) {
            throw new BarracudaException('Barracuda answered with a redirect, which is not followed.', 'redirect', $response->status());
        }
        if (! $response->successful()) {
            throw $this->apiError($response);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new BarracudaException('Barracuda returned an unreadable response.', 'bad_response', $response->status());
        }

        return $json;
    }

    private function apiError(Response $response): BarracudaException
    {
        $status = $response->status();
        $code = $this->text($response->json('code'), 60);
        $code = $code !== null ? preg_replace('/[^A-Za-z0-9_.-]/', '', $code) : null;

        // The traceId is Barracuda's own reference for support; it is safe to log (no credentials in it).
        $trace = $this->text($response->json('traceId'), 80);
        \Illuminate\Support\Facades\Log::info('Barracuda API error', ['status' => $status, 'code' => $code, 'traceId' => $trace !== null ? preg_replace('/[^A-Za-z0-9._:-]/', '', $trace) : null]);

        $hint = match (true) {
            $status === 400 => 'The request was not accepted.',
            $status === 401 => 'The token was rejected.',
            $status === 403 => 'The app is not allowed to read this account. Create the app on the partner (parent) account so it can read its child accounts.',
            $status === 404 => 'The account was not found.',
            $status === 429 => 'Barracuda is rate limiting requests; try again later.',
            $status >= 500 => 'Barracuda had a temporary problem; try again later.',
            default => 'The request was not accepted.',
        };

        return new BarracudaException(
            "Barracuda returned HTTP {$status}".($code ? " ({$code})" : '').". {$hint}",
            $status === 403 ? 'forbidden' : ($status === 404 ? 'not_found' : ($status === 429 ? 'throttled' : 'api_error')),
            $status,
        );
    }

    private function token(bool $fresh = false): string
    {
        $id = BarracudaSettings::clientId();
        $secret = BarracudaSettings::clientSecret();
        if ($id === '' || $secret === '') {
            throw new BarracudaException('No Barracuda client ID and secret are stored. Enter them in Settings > BarracudaONE.', 'no_credentials');
        }

        $key = $this->cacheKey($id, $secret);
        if (! $fresh) {
            try {
                $cached = Cache::get($key);
                if (is_string($cached) && $cached !== '') {
                    return Crypt::decryptString($cached);
                }
            } catch (Throwable) {
                // unreadable cache entry: fetch a new token
            }
        }

        try {
            $response = Http::asForm()->withHeaders(['User-Agent' => self::userAgent()])->withoutRedirecting()
                ->connectTimeout(10)->timeout(15)->retry(...$this->retryPolicy())->acceptJson()
                ->post(self::BASE.'/v1/authorization/token', [
                    'grant_type' => 'client_credentials',
                    'client_id' => $id,
                    'client_secret' => $secret,
                ]);
        } catch (Throwable $e) {
            throw new BarracudaException('Barracuda sign-in could not be reached ('.class_basename($e).').', 'token_unreachable');
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            $status = $response->status();
            $hint = match (true) {
                in_array($status, [400, 401, 403], true) => 'The client ID or secret was rejected. Check them in Barracuda (Settings > Apps & credentials); the secret is only shown once, so generate a new one if it was lost.',
                $status === 429 => 'Barracuda is rate limiting token requests; try again in a minute.',
                default => 'Try again later.',
            };

            throw new BarracudaException("Barracuda refused to issue a token (HTTP {$status}). {$hint}", 'token_failed', $status);
        }

        $ttl = max(60, min(3600, (int) $response->json('expires_in', 3600)) - 120);
        Cache::put($key, Crypt::encryptString($token), now()->addSeconds($ttl));

        return $token;
    }

    public function forgetToken(): void
    {
        Cache::forget($this->cacheKey(BarracudaSettings::clientId(), BarracudaSettings::clientSecret()));
    }

    private function cacheKey(string $id, string $secret): string
    {
        // The secret takes part in the key so rotating it can never reuse a token issued for the old one.
        return 'barracuda-one-token:'.hash('sha256', $id.'|'.$secret);
    }

    private function assertAccountId(string $id): void
    {
        if (! BarracudaSettings::isAccountId($id)) {
            throw new BarracudaException('The Barracuda account ID must be a number.', 'invalid_account_id');
        }
    }

    private function text(mixed $v, int $max = 255): ?string
    {
        if (! is_string($v) && ! is_numeric($v)) {
            return null;
        }
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Enum codes: letters, digits, underscore only. */
    private function code(mixed $v): ?string
    {
        $t = $this->text($v, 60);

        return $t === null ? null : (preg_replace('/[^A-Za-z0-9_]/', '', $t) ?: null);
    }

    private function date(mixed $v): ?string
    {
        if (! is_string($v) || $v === '') {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($v)->utc()->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }
}
