<?php

namespace App\Services\Barracuda;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Read-only client for the Barracuda Email Gateway Defense API (BETA; documented regions US and UK; an "Other" region
 * takes URLs the administrator got from Barracuda). Barracuda Campus, EGD API:
 *
 *   token   POST {auth url}, HTTP Basic (client ID : secret), form grant_type=client_credentials & scope=ess:account:read
 *   GET /beta/accounts/ess                          List Accounts      {resultsCount,pageNum,itemsTotal,pagesTotal,results[{accountName,accountId,region,status}]}
 *   GET /beta/accounts/{id}/ess/domains             List Domains       results[{domainId,domainName,status,type}]
 *   GET /beta/accounts/{id}/ess/statistics          Get Statistics     ?type=email&period=24h&count=30 -> inbound/outbound {"action:threat_type:reason": {ISO time: count}}
 *   paging: ?page=0..100&size=1..100
 *
 * Both URLs must be https on *.barracudanetworks.com (BarracudaUrl), redirects are never followed and the token is cached encrypted.
 */
class EgdClient
{
    use RetriesTransientFailures;

    public const SCOPE = 'ess:account:read';
    private const MAX_PAGES = 50;
    private const PAGE_SIZE = 100;

    /** @return list<array{id:string,name:string,region:?string,status:?string}> */
    public function accounts(): array
    {
        $out = [];
        foreach ($this->pages('/beta/accounts/ess') as $r) {
            $id = (string) ($r['accountId'] ?? '');
            if (! BarracudaSettings::isAccountId($id)) {
                continue;
            }
            $out[$id] = [
                'id' => $id,
                'name' => $this->text($r['accountName'] ?? null) ?? 'Account '.$id,
                'region' => $this->text($r['region'] ?? null, 20),
                'status' => $this->code($r['status'] ?? null),
            ];
        }

        return array_values($out);
    }

    /** @return list<array{id:string,name:string,status:?string,type:?string}> */
    public function domains(string $accountId): array
    {
        $this->assertAccountId($accountId);
        $out = [];
        foreach ($this->pages('/beta/accounts/'.$accountId.'/ess/domains') as $r) {
            $name = $this->text($r['domainName'] ?? null);
            if ($name === null) {
                continue;
            }
            $out[] = ['id' => (string) ($r['domainId'] ?? ''), 'name' => strtolower($name), 'status' => $this->code($r['status'] ?? null), 'type' => $this->code($r['type'] ?? null)];
        }

        return $out;
    }

    /**
     * Account-level email statistics, reduced to totals (see EgdStatistics). period 24h = daily blocks, count 1-30.
     *
     * @return array{period:string,count:int,inbound:array,outbound:array}
     */
    public function statistics(string $accountId, string $period = '24h', int $count = 30): array
    {
        $this->assertAccountId($accountId);
        $period = $period === '1h' ? '1h' : '24h';
        $count = max(1, min($period === '1h' ? 168 : 30, $count));

        $json = $this->getJson('/beta/accounts/'.$accountId.'/ess/statistics', ['type' => 'email', 'period' => $period, 'count' => $count]);

        return [
            'period' => $period,
            'count' => $count,
            'inbound' => is_array($json['inbound'] ?? null) ? $json['inbound'] : [],
            'outbound' => is_array($json['outbound'] ?? null) ? $json['outbound'] : [],
        ];
    }

    /** Fresh token plus the first page of accounts. @return array{ok:true,accounts:int} */
    public function test(): array
    {
        $this->token(true);
        $json = $this->getJson('/beta/accounts/ess', ['page' => 0, 'size' => 1]);

        return ['ok' => true, 'accounts' => (int) ($json['itemsTotal'] ?? count((array) ($json['results'] ?? [])))];
    }

    /** @return \Generator<int,array> */
    private function pages(string $path): \Generator
    {
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $json = $this->getJson($path, ['page' => $page, 'size' => self::PAGE_SIZE]);
            foreach ((array) ($json['results'] ?? []) as $r) {
                if (is_array($r)) {
                    yield $r;
                }
            }
            if ($page + 1 >= (int) ($json['pagesTotal'] ?? 1)) {
                return;
            }
        }
    }

    private function getJson(string $path, array $query = [], bool $retryAuth = true): array
    {
        $base = BarracudaSettings::egdApiBase();
        if ($base === null) {
            throw new BarracudaException('The Email Gateway Defense API URL is missing or is not an https *.barracudanetworks.com address.', 'invalid_url');
        }

        $token = $this->token();

        try {
            $response = Http::withHeaders(['User-Agent' => BarracudaClient::userAgent()])->withToken($token)->withoutRedirecting()
                ->connectTimeout(10)->timeout(30)->retry(...$this->retryPolicy())->acceptJson()->get($base.$path, $query);
        } catch (Throwable $e) {
            throw new BarracudaException('The Email Gateway Defense API could not be reached ('.class_basename($e).').', 'unreachable');
        }

        if (in_array($response->status(), [401, 403], true) && $retryAuth) {
            $this->forgetToken();

            return $this->getJson($path, $query, false);
        }
        if ($response->redirect()) {
            throw new BarracudaException('The Email Gateway Defense API answered with a redirect, which is not followed.', 'redirect', $response->status());
        }
        if (! $response->successful()) {
            throw $this->apiError($response);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new BarracudaException('The Email Gateway Defense API returned an unreadable response.', 'bad_response', $response->status());
        }

        return $json;
    }

    private function apiError(Response $response): BarracudaException
    {
        $status = $response->status();
        $hint = match (true) {
            $status === 401 => 'The token was rejected.',
            $status === 403 => 'The application is not allowed to read this account (it needs the ess:account:read scope), or this region does not offer the API.',
            $status === 404 => 'Not found. The API may not be available in your region yet: ask Barracuda for the API URL and choose Other.',
            $status === 429 => 'Barracuda is rate limiting requests; try again later.',
            $status >= 500 => 'Barracuda had a temporary problem; try again later.',
            default => 'The request was not accepted.',
        };

        return new BarracudaException("The Email Gateway Defense API returned HTTP {$status}. {$hint}", $status === 403 ? 'forbidden' : ($status === 404 ? 'not_found' : 'api_error'), $status);
    }

    private function token(bool $fresh = false): string
    {
        $e = BarracudaSettings::egd();
        $id = trim((string) $e['client_id']);
        $secret = (string) $e['client_secret'];
        $url = BarracudaSettings::egdAuthUrl();

        if ($id === '' || $secret === '') {
            throw new BarracudaException('No Email Gateway Defense client ID and secret are stored. Enter them in Settings > BarracudaONE.', 'no_credentials');
        }
        if ($url === null) {
            throw new BarracudaException('The Email Gateway Defense token URL is missing or is not an https *.barracudanetworks.com address.', 'invalid_url');
        }

        $key = 'barracuda-egd-token:'.hash('sha256', $url.'|'.$id.'|'.$secret);
        if (! $fresh) {
            try {
                $cached = Cache::get($key);
                if (is_string($cached) && $cached !== '') {
                    return Crypt::decryptString($cached);
                }
            } catch (Throwable) {
                // fetch a new token
            }
        }

        try {
            $response = Http::asForm()->withBasicAuth($id, $secret)->withHeaders(['User-Agent' => BarracudaClient::userAgent()])->withoutRedirecting()
                ->connectTimeout(10)->timeout(15)->retry(...$this->retryPolicy())->acceptJson()
                ->post($url, ['grant_type' => 'client_credentials', 'scope' => self::SCOPE]);
        } catch (Throwable $ex) {
            throw new BarracudaException('Barracuda Token Service could not be reached ('.class_basename($ex).').', 'token_unreachable');
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new BarracudaException("The Barracuda Token Service refused to issue a token (HTTP {$response->status()}). Check the client ID and secret, and that the application has the ess:account:read scope and was registered in the same region.", 'token_failed', $response->status());
        }

        $ttl = max(60, min(3600, (int) $response->json('expires_in', 3600)) - 120);
        Cache::put($key, Crypt::encryptString($token), now()->addSeconds($ttl));

        return $token;
    }

    public function forgetToken(): void
    {
        $e = BarracudaSettings::egd();
        $url = BarracudaSettings::egdAuthUrl();
        if ($url !== null) {
            Cache::forget('barracuda-egd-token:'.hash('sha256', $url.'|'.trim((string) $e['client_id']).'|'.(string) $e['client_secret']));
        }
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

    private function code(mixed $v): ?string
    {
        $t = $this->text($v, 40);

        return $t === null ? null : (preg_replace('/[^A-Za-z0-9_]/', '', $t) ?: null);
    }
}
