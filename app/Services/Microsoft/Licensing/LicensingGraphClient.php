<?php

namespace App\Services\Microsoft\Licensing;

use App\Services\Microsoft\Partner\PartnerGraphClient;
use App\Services\Microsoft\Partner\PartnerSettings;
use Illuminate\Http\Client\Response;
use Throwable;

/**
 * Read-only Graph calls in ONE customer tenant, using the delegated token from LicensingAuth:
 *   GET /subscribedSkus                                         (LicenseAssignment.Read.All)
 *   GET /users?$select=id,displayName,userPrincipalName,accountEnabled,assignedLicenses   (User.Read.All)
 * Only graph.microsoft.com over https; redirects are never followed; @odata.nextLink must point at the same host;
 * every request has a timeout; pages are capped.
 */
class LicensingGraphClient
{
    use \App\Services\Barracuda\RetriesTransientFailures;

    /** Graph sends Retry-After in the tens of seconds when throttling; these calls run in queued jobs, so wait up to 20 s inline. */
    protected function retryAfterCapMs(): int
    {
        return 20000;
    }

    private const GRAPH = 'https://graph.microsoft.com/v1.0';
    private const MAX_PAGES = 200;

    public function __construct(private readonly LicensingAuth $auth)
    {
    }

    /**
     * @return list<array{sku_id:string,sku_part_number:string,applies_to:?string,capability_status:?string,prepaid_enabled:int,prepaid_suspended:int,prepaid_warning:int,consumed_units:int}>
     *
     * @throws LicensingException
     */
    public function subscribedSkus(string $tenantId): array
    {
        $out = [];
        foreach ($this->pages($tenantId, self::GRAPH.'/subscribedSkus') as $row) {
            $id = strtolower(trim((string) ($row['skuId'] ?? '')));
            $part = trim((string) ($row['skuPartNumber'] ?? ''));
            if (! PartnerSettings::isGuid($id) || $part === '') {
                continue;
            }
            $prepaid = (array) ($row['prepaidUnits'] ?? []);
            $out[] = [
                'sku_id' => $id,
                'sku_part_number' => mb_substr($part, 0, 120),
                'applies_to' => ($a = $this->text($row['appliesTo'] ?? null, 20)),
                'capability_status' => $this->text($row['capabilityStatus'] ?? null, 30),
                'prepaid_enabled' => max(0, (int) ($prepaid['enabled'] ?? 0)),
                'prepaid_suspended' => max(0, (int) ($prepaid['suspended'] ?? 0)),
                'prepaid_warning' => max(0, (int) ($prepaid['warning'] ?? 0)),
                'consumed_units' => max(0, (int) ($row['consumedUnits'] ?? 0)),
            ];
        }

        return $out;
    }

    /**
     * Users that hold at least one licence.
     *
     * @return list<array{user_object_id:string,display_name:?string,user_principal_name:?string,account_enabled:bool,sku_ids:list<string>}>
     *
     * @throws LicensingException
     */
    public function licensedUsers(string $tenantId): array
    {
        $url = self::GRAPH.'/users?$select=id,displayName,userPrincipalName,accountEnabled,assignedLicenses&$top=999';
        $out = [];
        foreach ($this->pages($tenantId, $url) as $row) {
            $id = strtolower(trim((string) ($row['id'] ?? '')));
            if (! PartnerSettings::isGuid($id)) {
                continue;
            }
            $skus = [];
            foreach ((array) ($row['assignedLicenses'] ?? []) as $l) {
                $sku = strtolower(trim((string) ($l['skuId'] ?? '')));
                if (PartnerSettings::isGuid($sku)) {
                    $skus[$sku] = $sku;
                }
            }
            if ($skus === []) {
                continue;
            }
            $out[] = [
                'user_object_id' => $id,
                'display_name' => $this->text($row['displayName'] ?? null, 255),
                'user_principal_name' => $this->text($row['userPrincipalName'] ?? null, 255),
                'account_enabled' => ($row['accountEnabled'] ?? true) !== false,
                'sku_ids' => array_values($skus),
            ];
        }

        return $out;
    }

    /** @return \Generator<int,array> */
    private function pages(string $tenantId, string $url): \Generator
    {
        for ($page = 0; $url !== null; $page++) {
            if ($page >= self::MAX_PAGES) {
                throw new LicensingException('Microsoft returned more pages than expected; this tenant was skipped.', 'bad_response');
            }

            $json = $this->getJson($tenantId, $url);
            foreach ((array) ($json['value'] ?? []) as $item) {
                if (is_array($item)) {
                    yield $item;
                }
            }

            $next = $json['@odata.nextLink'] ?? null;
            $url = null;
            if ($next !== null && $next !== '') {
                if (! is_string($next) || ! PartnerGraphClient::isGraphUrl($next)) {
                    throw new LicensingException('Microsoft returned a next-page link to an unexpected host; this tenant was skipped.', 'unsafe_next_link');
                }
                $url = $next;
            }
        }
    }

    /** @throws LicensingException */
    private function getJson(string $tenantId, string $url, bool $retryAuth = true): array
    {
        if (! PartnerGraphClient::isGraphUrl($url)) {
            throw new LicensingException('Refusing to call a non-Microsoft Graph URL.', 'unsafe_next_link');
        }

        $token = $this->auth->accessTokenFor($tenantId);

        try {
            $response = \Illuminate\Support\Facades\Http::withToken($token)->withoutRedirecting()->timeout(30)->retry(...$this->retryPolicy())->acceptJson()->get($url);
        } catch (Throwable $e) {
            throw new LicensingException('Microsoft Graph could not be reached ('.class_basename($e).').', 'unreachable');
        }

        if ($response->status() === 401 && $retryAuth) {
            $this->auth->forgetToken($tenantId);

            return $this->getJson($tenantId, $url, false);
        }
        if ($response->redirect()) {
            throw new LicensingException('Microsoft Graph answered with a redirect, which is not followed.', 'bad_response', $response->status());
        }
        if (! $response->successful()) {
            throw $this->graphError($response);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new LicensingException('Microsoft Graph returned an unreadable response.', 'bad_response', $response->status());
        }

        return $json;
    }

    private function graphError(Response $response): LicensingException
    {
        $status = $response->status();
        $code = $this->text($response->json('error.code'), 80);
        $code = $code !== null ? preg_replace('/[^A-Za-z0-9_.-]/', '', $code) : null;

        if ($status === 429) {
            return new LicensingException('Microsoft is throttling requests; this tenant will be retried on the next sync.', 'throttled', 429, LicensingAuth::retryAfter($response));
        }
        if ($status === 403) {
            return new LicensingException(
                'Microsoft Graph refused access'.($code ? " ({$code})" : '').'. The authorised partner account probably has no Global Reader role for this customer (check the GDAP relationship and security group), or the app permissions were not consented.',
                'no_gdap_role', 403
            );
        }

        $hint = $status === 401 ? 'The token was rejected.' : ($status >= 500 ? 'Microsoft Graph had a temporary problem.' : 'The request was not accepted.');

        return new LicensingException("Microsoft Graph returned HTTP {$status}".($code ? " ({$code})" : '').". {$hint}", 'graph_error', $status);
    }

    private function text(mixed $v, int $max): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $v) ?? '');

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
