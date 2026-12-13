<?php

namespace App\Services\Halo;

use App\Models\Setting;
use App\Services\Integrations\IntegrationApiException;
use App\Services\Integrations\IntegrationConfigurationException;
use App\Services\Integrations\IntegrationHttp;
use App\Support\WhoisFormatter;
use Generator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class HaloPsaClient
{
    public const PROVIDER = 'halo';

    /** Delimiters of the block DomainDash owns inside an asset's notes. */
    public const NOTES_BEGIN = '[[DOMAINDASH-BEGIN]]';
    public const NOTES_END = '[[DOMAINDASH-END]]';

    /**
     * Query parameter for "changed since" on asset lists. Halo tenants that do
     * not know it ignore it (full list is returned), so a daily full
     * reconcile remains the safety net. Unverified against a live tenant.
     */
    public const ASSET_SINCE_PARAM = 'lastupdatefromdate';

    protected string $baseUrl;
    protected string $authServer;
    protected ?string $tenant;
    protected ?string $clientId;
    protected ?string $clientSecret;

    /** @var array<int,array> */
    protected array $siteCache = [];

    public function __construct()
    {
        $halo = Setting::get('halo', []);

        // Resource server URL (without the /api suffix, which is re-added per request)
        $baseUrl = rtrim((string) ($halo['base_url'] ?? ''), '/');
        $baseUrl = preg_replace('#/api$#i', '', $baseUrl);

        if ($baseUrl === '') {
            throw new IntegrationConfigurationException('HaloPSA base URL is not configured.');
        }

        $authServer = isset($halo['auth_server']) && $halo['auth_server'] !== ''
            ? rtrim((string) $halo['auth_server'], '/')
            : $baseUrl . '/auth';

        // Credentials are sent to these hosts: require TLS.
        foreach (['base URL' => $baseUrl, 'authorisation server URL' => $authServer] as $label => $url) {
            if (! preg_match('#^https://[^/\s]+#i', $url)) {
                throw new IntegrationConfigurationException("HaloPSA {$label} must use https://.");
            }
        }

        $this->baseUrl      = $baseUrl;
        $this->authServer   = $authServer;
        $this->tenant       = isset($halo['tenant']) && $halo['tenant'] !== '' ? (string) $halo['tenant'] : null;
        $this->clientId     = $halo['client_id'] ?? null;
        $this->clientSecret = $halo['api_key'] ?? null;
    }

    /**
     * Is Halo configured well enough to attempt calls? (No exceptions.)
     */
    public static function isConfigured(): bool
    {
        $halo = Setting::get('halo', []);

        return ! empty($halo['base_url']) && ! empty($halo['client_id']) && ! empty($halo['api_key']);
    }

    /**
     * Human reason why Halo cannot be used, or null when configured. Separates
     * "never configured" from "saved but unreadable" (APP_KEY changed).
     */
    public static function configurationProblem(): ?string
    {
        if (self::isConfigured()) {
            return null;
        }

        if (! empty(\App\Casts\EncryptedSettingValue::$decryptFailures['halo'])) {
            return 'HaloPSA settings could not be decrypted (was APP_KEY changed?). Re-enter the HaloPSA credentials in Settings → HaloPSA.';
        }

        return 'HaloPSA is not configured. Set the base URL, client ID and API key in Settings → HaloPSA.';
    }

    /**
     * Custom field ids of the Domain asset type (tenant specific; defaults are
     * the values this integration was built against).
     *
     * 0 means the data point is mapped to "don't sync".
     *
     * @return array{domain:int,expiry:int,nameservers:int,whois:int}
     */
    public static function assetFieldIds(): array
    {
        return HaloAssetMapping::fromSettings()->fieldIds;
    }

    // ------------------------------------------------------------------
    // Auth: the one and only token path
    // ------------------------------------------------------------------

    /**
     * Cache key is scoped to tenant/base_url/auth server/client credentials so
     * changing any of them in Settings never re-uses another identity's token.
     */
    public function tokenCacheKey(): string
    {
        return 'halo_api_access_token_' . sha1(implode('|', [
            $this->baseUrl,
            $this->authServer,
            (string) $this->tenant,
            (string) $this->clientId,
            sha1((string) $this->clientSecret),
        ]));
    }

    public function forgetAccessToken(): void
    {
        Cache::forget($this->tokenCacheKey());
    }

    protected function getAccessToken(): string
    {
        $key = $this->tokenCacheKey();

        if ($token = Cache::get($key)) {
            return $token;
        }

        if (! $this->clientId || ! $this->clientSecret) {
            throw new IntegrationConfigurationException(
                'HaloPSA API is not fully configured. Please set Authorisation server, Client ID and API key.'
            );
        }

        // One worker fetches the token; concurrent callers wait and re-use it.
        try {
            return Cache::lock($key . ':lock', (int) config('integrations.halo.token_lock_seconds', 10))
                ->block(5, function () use ($key) {
                    return Cache::get($key) ?: $this->fetchAccessToken($key);
                });
        } catch (LockTimeoutException) {
            return Cache::get($key) ?: $this->fetchAccessToken($key);
        }
    }

    protected function fetchAccessToken(string $cacheKey): string
    {
        $tokenUrl = $this->authServer . '/token';
        if ($this->tenant) {
            $tokenUrl .= '?tenant=' . urlencode($this->tenant);
        }

        $response = IntegrationHttp::send(
            self::PROVIDER,
            'POST',
            $tokenUrl,
            fn () => IntegrationHttp::pending('', [], self::PROVIDER)->asForm()->post($tokenUrl, [
                'grant_type'    => 'client_credentials',
                'client_id'     => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope'         => 'all',
            ]),
            idempotent: true // token issuance has no side effects worth protecting
        );

        $data = $response->json();
        $token = is_array($data) ? ($data['access_token'] ?? null) : null;

        if (! $token) {
            throw new IntegrationApiException(
                'HaloPSA auth failed: no access_token in response.',
                self::PROVIDER,
                $response->status()
            );
        }

        $ttl = isset($data['expires_in']) ? max(60, (int) $data['expires_in'] - 60) : 600;
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }

    // ------------------------------------------------------------------
    // Core request + pagination
    // ------------------------------------------------------------------

    /**
     * Core request helper. Throws IntegrationApiException on any non-2xx.
     * Only GETs are retried (429/5xx/connection) - POSTs are sent once.
     *
     * Supported $options: query (array), json (array), body (string) with
     * content_type (string).
     */
    protected function request(string $method, string $uri, array $options = []): array
    {
        $method = strtoupper($method);
        $uri = ltrim($uri, '/');
        if (stripos($uri, 'api/') !== 0) {
            $uri = 'api/' . $uri;
        }
        $url = $this->baseUrl . '/' . $uri;
        $idempotent = $method === 'GET';

        $reauthenticated = false;

        while (true) {
            try {
                $response = IntegrationHttp::send(
                    self::PROVIDER,
                    $method,
                    $url,
                    fn () => $this->dispatch($method, $url, $options),
                    $idempotent
                );
            } catch (IntegrationApiException $e) {
                // An expired/revoked token is rejected before processing: safe to refresh once and resend.
                if ($e->status === 401 && ! $reauthenticated) {
                    $reauthenticated = true;
                    $this->forgetAccessToken();
                    continue;
                }

                // Let the operator see exactly what Halo rejected (sanitized, truncated).
                if ($e->status !== null && $e->status >= 400 && $e->status < 500) {
                    Log::warning('HaloPSA rejected request', [
                        'method' => $method,
                        'url' => \App\Support\SyncErrorSanitizer::clean($url, 300),
                        'status' => $e->status,
                        'response' => \App\Support\SyncErrorSanitizer::clean((string) $e->responseBody, 500),
                    ]);
                }

                throw $e;
            }

            $json = $response->json();

            return is_array($json) ? $json : [];
        }
    }

    private function dispatch(string $method, string $url, array $options)
    {
        $pending = IntegrationHttp::pending('', [], self::PROVIDER)
            ->withToken($this->getAccessToken())
            ->acceptJson();

        $query = $options['query'] ?? [];

        if (isset($options['body'])) {
            $pending = $pending->withBody((string) $options['body'], $options['content_type'] ?? 'application/json');

            return $pending->send($method, $url, ['query' => $query]);
        }

        if (isset($options['json'])) {
            $pending = $pending->withBody(json_encode($options['json'], JSON_UNESCAPED_SLASHES), 'application/json');

            return $pending->send($method, $url, ['query' => $query]);
        }

        return $pending->send($method, $url, ['query' => $query]);
    }

    /**
     * Pull the record list out of Halo's wrapper object.
     */
    protected function extractList(array $result, array $keys): array
    {
        foreach ($keys as $key) {
            if (isset($result[$key]) && is_array($result[$key])) {
                return array_values(array_filter($result[$key], 'is_array'));
            }
        }

        foreach (['data', 'Results'] as $key) {
            if (isset($result[$key]) && is_array($result[$key])) {
                return array_values(array_filter($result[$key], 'is_array'));
            }
        }

        if (array_is_list($result)) {
            return array_values(array_filter($result, 'is_array'));
        }

        return [];
    }

    /**
     * Walk a Halo list endpoint page by page (pageinate=true, page_size,
     * page_no). Yields one array of rows per page; stops on a short page or
     * once record_count rows have been seen.
     *
     * @return Generator<int, array>
     */
    public function paginate(string $uri, array $query, array $listKeys, ?int $pageSize = null): Generator
    {
        $pageSize ??= (int) config('integrations.halo.page_size', 100);
        $maxPages = (int) config('integrations.halo.max_pages', 500);
        $page = 1;
        $seen = 0;
        $previousFirstId = null;

        do {
            $result = $this->request('GET', $uri, [
                'query' => array_merge($query, [
                    'pageinate' => 'true',
                    'page_size' => $pageSize,
                    'page_no'   => $page,
                ]),
            ]);

            $rows = $this->extractList($result, $listKeys);
            $total = isset($result['record_count']) ? (int) $result['record_count'] : null;

            $firstId = $rows[0]['id'] ?? $rows[0]['Id'] ?? null;
            if ($page > 1 && $firstId !== null && $firstId === $previousFirstId) {
                // Server ignored page_no and repeated itself: avoid looping forever.
                return;
            }
            $previousFirstId = $firstId;

            if ($rows !== []) {
                yield $rows;
            }

            $seen += count($rows);
            $more = count($rows) >= $pageSize && ($total === null || $seen < $total);
            $page++;
        } while ($more && $page <= $maxPages);
    }

    /**
     * @return array<int,array> every row of every page
     */
    protected function paginateAll(string $uri, array $query, array $listKeys, ?int $pageSize = null): array
    {
        $all = [];
        foreach ($this->paginate($uri, $query, $listKeys, $pageSize) as $rows) {
            array_push($all, ...$rows);
        }

        return $all;
    }

    // ------------------------------------------------------------------
    // Clients
    // ------------------------------------------------------------------

    /**
     * @return Generator<int, array>
     */
    public function clientPages(bool $includeInactive = false): Generator
    {
        return $this->paginate('client', [
            'order' => 'name',
            'includeinactive' => $includeInactive ? 'true' : 'false',
        ], ['clients']);
    }

    /**
     * List every Halo client (all pages).
     */
    public function listClients(bool $includeInactive = false): array
    {
        $all = [];
        foreach ($this->clientPages($includeInactive) as $rows) {
            array_push($all, ...$rows);
        }

        return $all;
    }

    /**
     * Get a single client by ID
     */
    public function getClient(int $clientId): array
    {
        return $this->request('GET', 'client/' . $clientId);
    }

    // ------------------------------------------------------------------
    // Assets
    // ------------------------------------------------------------------

    /**
     * The asset type DomainDash pushes to: the one picked in Settings
     * (halo.asset_type_id, no API call), else the type named "Domain"
     * (looked up once, cached 24h) for installs that never picked one.
     */
    public function getDomainAssetTypeId(): ?int
    {
        if ($configured = HaloAssetMapping::fromSettings()->typeId) {
            return $configured;
        }

        $key = 'halo_domain_asset_type_' . sha1($this->baseUrl . '|' . (string) $this->tenant);

        if ($cached = Cache::get($key)) {
            return (int) $cached;
        }

        $types = $this->paginateAll('assettype', [], ['assettypes']);

        foreach ($types as $type) {
            $name = $type['name'] ?? $type['Name'] ?? null;
            if ($name && strcasecmp(trim($name), 'Domain') === 0) {
                $id = (int) ($type['id'] ?? $type['Id'] ?? 0);
                if ($id > 0) {
                    Cache::put($key, $id, (int) config('integrations.halo.domain_asset_type_ttl', 86400));

                    return $id;
                }
            }
        }

        Log::warning('Could not find Domain asset type in HaloPSA');

        return null;
    }

    /**
     * Walk assets page by page, filtered server-side.
     *
     * @return Generator<int, array>
     */
    public function assetPages(?int $clientId = null, ?int $assetTypeId = null, ?string $modifiedSince = null): Generator
    {
        $query = [];
        if ($clientId) {
            $query['client_id'] = $clientId;
        }
        if ($assetTypeId) {
            $query['assettype_id'] = $assetTypeId;
        }
        if ($modifiedSince) {
            $query[self::ASSET_SINCE_PARAM] = $modifiedSince;
        }

        return $this->paginate('asset', $query, ['assets']);
    }

    /**
     * List all assets for a given client (every page).
     */
    public function listAssetsForClient(int $clientId, ?int $assetTypeId = null): array
    {
        $all = [];
        foreach ($this->assetPages($clientId, $assetTypeId) as $rows) {
            array_push($all, ...$rows);
        }

        return $all;
    }

    /**
     * List only "Domain" assets for a client (server-side asset type filter).
     */
    public function listDomainAssetsForClient(int $clientId): array
    {
        $typeId = $this->getDomainAssetTypeId();

        if (! $typeId) {
            return [];
        }

        return $this->listAssetsForClient($clientId, $typeId);
    }

    /**
     * Flatten a Halo asset row to the fields DomainDash stores locally.
     */
    public static function normalizeAsset(array $asset): array
    {
        $typeName = $asset['assettype_name']
            ?? $asset['assettypename']
            ?? $asset['AssetTypeName']
            ?? $asset['asset_type_name']
            ?? ($asset['AssetType']['Name'] ?? $asset['AssetType']['name'] ?? null);

        $updated = $asset['datemodified'] ?? $asset['lastupdate'] ?? $asset['last_updated'] ?? null;
        $ts = $updated ? strtotime((string) $updated) : false;

        return [
            'halo_id'          => (int) ($asset['id'] ?? $asset['Id'] ?? 0),
            'halo_client_id'   => (int) ($asset['client_id'] ?? $asset['clientid'] ?? $asset['ClientId'] ?? 0),
            'assettype_id'     => (int) ($asset['assettype_id'] ?? $asset['AssetTypeId'] ?? 0),
            'assettype_name'   => $typeName,
            'name'             => $asset['name'] ?? $asset['Name'] ?? $asset['key_field'] ?? null,
            'inventory_number' => $asset['inventory_number']
                ?? $asset['InventoryNumber']
                ?? $asset['inventory_id']
                ?? $asset['key_field']
                ?? $asset['KeyField']
                ?? null,
            'remote_updated_at' => $ts ? gmdate('Y-m-d H:i:s', $ts) : null,
        ];
    }

    /**
     * Get a single asset by ID
     */
    public function getAsset(int $assetId): array
    {
        return $this->request('GET', 'asset/' . $assetId);
    }

    /**
     * Create a domain asset
     */
    public function createDomainAsset(array $data): array
    {
        // Halo's Asset POST endpoint expects an array of assets, even when
        // creating a single item. Sending a plain object results in a 400 with
        // "Cannot deserialize the current JSON object". Wrap the payload in an
        // array to match the expected contract. Single attempt: no blind retry.
        $result = $this->request('POST', 'asset', [
            'json' => [$data],
        ]);

        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            return $result[0];
        }

        return $result;
    }

    /**
     * Update an asset
     */
    public function updateAsset(int $assetId, array $data): array
    {
        // Halo asset updates use POST on /asset with an array payload, the same
        // shape as create. Including the ID tells Halo to update instead of
        // create. Using PUT on /asset/{id} returns 405.
        $payload = array_merge(['id' => $assetId], $data);

        $result = $this->request('POST', 'asset', [
            'json' => [$payload],
        ]);

        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            return $result[0];
        }

        return $result;
    }

    /**
     * Find an asset for a client by inventory number / domain name.
     * Throws on API failure (never "null because the call failed").
     */
    public function findAssetByInventory(int $clientId, int $assetTypeId, string $inventoryNumber): ?array
    {
        foreach ($this->paginate('asset', [
            'client_id' => $clientId,
            'assettype_id' => $assetTypeId,
            'search' => $inventoryNumber,
        ], ['assets']) as $assets) {
            foreach ($assets as $asset) {
                $inventory = self::normalizeAsset($asset)['inventory_number'];

                if ($inventory && strcasecmp((string) $inventory, $inventoryNumber) === 0) {
                    return $asset;
                }
            }
        }

        return null;
    }

    /**
     * Try to determine the default site for a client
     */
    public function getDefaultSiteForClient(int $clientId): array
    {
        if (isset($this->siteCache[$clientId])) {
            return $this->siteCache[$clientId];
        }

        $client = $this->getClient($clientId);

        $siteId = $client['site_id']
            ?? $client['siteid']
            ?? $client['SiteId']
            ?? $client['site_id_default']
            ?? null;

        $siteName = $client['site_name']
            ?? $client['sitename']
            ?? $client['SiteName']
            ?? null;

        // If no direct site info is present, try the sites list
        if ((!$siteId || !$siteName) && isset($client['sites']) && is_array($client['sites'])) {
            foreach ($client['sites'] as $site) {
                $candidateName = $site['name'] ?? $site['Name'] ?? null;
                $candidateId = $site['id'] ?? $site['Id'] ?? null;

                if ($candidateName && strcasecmp($candidateName, 'Main') === 0) {
                    $siteId = $candidateId ?? $siteId;
                    $siteName = $candidateName;
                    break;
                }

                if (!$siteId && $candidateId) {
                    $siteId = $candidateId;
                    $siteName = $candidateName;
                }
            }
        }

        if (!$siteName && $siteId) {
            $siteName = 'Main';
        }

        return $this->siteCache[$clientId] = [
            'site_id' => $siteId,
            'site_name' => $siteName,
        ];
    }

    /**
     * Replace (or insert) the DomainDash-managed block inside asset notes.
     * Re-running with the same content yields identical notes (idempotent);
     * text outside the markers is never touched.
     */
    public static function replaceManagedBlock(string $notes, string $block): string
    {
        $managed = self::NOTES_BEGIN . "\n" . trim($block) . "\n" . self::NOTES_END;

        $pattern = '/' . preg_quote(self::NOTES_BEGIN, '/') . '.*?' . preg_quote(self::NOTES_END, '/') . '/s';

        if (preg_match($pattern, $notes)) {
            return preg_replace_callback($pattern, fn () => $managed, $notes, 1);
        }

        $notes = rtrim($notes);

        return $notes === '' ? $managed : $notes . "\n\n" . $managed;
    }

    /**
     * Update domain asset notes with DNS/WHOIS info. Exceptions propagate.
     */
    public function syncDomainAssetDns(\App\Models\Domain $domain, int $assetId, ?array $dnsRecords = null): array
    {
        $asset = $this->getAsset($assetId);
        $currentNotes = (string) ($asset['notes'] ?? $asset['Notes'] ?? '');

        $dnsNotes = $this->formatDnsRecordsForNotes($dnsRecords ?? []);

        $whoisNotes = WhoisFormatter::formatText(
            $domain->whois_data ?? [],
            $domain->name,
            $domain->whois_synced_at
        );

        $lines = [];
        $lines[] = '=== DomainDash Domain Info ===';
        $lines[] = 'Domain: ' . $domain->name;
        if ($domain->registrar) {
            $lines[] = 'Registrar: ' . $domain->registrar;
        }
        if ($domain->expiry_date) {
            $lines[] = 'Expiry: ' . $domain->expiry_date;
        }
        $lines[] = '';
        $lines[] = $dnsNotes;

        if ($whoisNotes) {
            $lines[] = '';
            $lines[] = $whoisNotes;
        }

        $newNotes = self::replaceManagedBlock($currentNotes, implode("\n", $lines));

        $result = $this->updateAsset($assetId, ['notes' => $newNotes]);

        return [
            'success' => true,
            'asset_id' => $assetId,
            'data' => $result,
        ];
    }

    /**
     * Format DNS records for notes
     */
    protected function formatDnsRecordsForNotes(array $dnsRecords): string
    {
        if (empty($dnsRecords)) {
            return "No DNS records available.";
        }

        $notes = "=== DNS Records (Auto-synced) ===\n";
        $notes .= "Last Updated: " . now()->format('Y-m-d H:i:s') . "\n\n";

        $recordsByType = [];
        foreach ($dnsRecords as $record) {
            $type = is_object($record) ? ($record->type ?? 'UNKNOWN') : ($record['type'] ?? 'UNKNOWN');
            if (!isset($recordsByType[$type])) {
                $recordsByType[$type] = [];
            }
            $recordsByType[$type][] = $record;
        }

        foreach ($recordsByType as $type => $records) {
            $notes .= "--- {$type} Records ---\n";
            foreach ($records as $record) {
                if (is_object($record)) {
                    $hostname = $record->hostName ?? $record->hostname ?? '';
                    $content = $record->content ?? '';
                    $ttl = $record->ttl ?? '';
                    $prio = isset($record->prio) && $record->prio > 0 ? " (Priority: {$record->prio})" : '';
                } else {
                    $hostname = $record['hostName'] ?? $record['hostname'] ?? '';
                    $content = $record['content'] ?? '';
                    $ttl = $record['ttl'] ?? '';
                    $prio = isset($record['prio']) && $record['prio'] > 0 ? " (Priority: {$record['prio']})" : '';
                }
                
                $notes .= "  {$hostname} -> {$content} [TTL: {$ttl}]{$prio}\n";
            }
            $notes .= "\n";
        }

        return $notes;
    }

    // ------------------------------------------------------------------
    // Tickets
    // ------------------------------------------------------------------

    private function ticketCacheVersion(): int
    {
        return (int) Cache::get('halo_tickets_version', 1);
    }

    /** Drop cached ticket lists/details after any ticket write. */
    private function bumpTicketCache(): void
    {
        Cache::add('halo_tickets_version', 1, 86400 * 30);
        Cache::increment('halo_tickets_version');
    }

    private function ticketCacheKey(string $kind, array $parts): string
    {
        return 'halo_' . $kind . '_' . sha1($this->baseUrl . '|' . $this->ticketCacheVersion() . '|' . json_encode($parts));
    }

    /**
     * Create a ticket. The POST is attempted once per payload shape and only
     * falls through to the next shape when Halo *rejects* the shape (4xx); a
     * 5xx/timeout is rethrown because the ticket may already exist.
     */
    public function createTicket(array $data): array
    {
        $payloads = [
            $data,
            [$data],
        ];

        $lastError = null;
        foreach ($payloads as $payload) {
            try {
                $result = $this->request('POST', 'Tickets', [
                    'json' => $payload,
                ]);
                $this->bumpTicketCache();

                return $this->extractTicketPayload($result);
            } catch (IntegrationApiException $exception) {
                if (! $exception->isRequestRejected()) {
                    throw $exception;
                }
                $lastError = $exception->getMessage();
                Log::warning('Halo rejected ticket create payload shape.', [
                    'wrapped' => array_is_list($payload),
                    'error' => $lastError,
                ]);
            }
        }

        $suffix = $lastError ? ' Last error: ' . $lastError : '';
        throw new \RuntimeException('Unable to create ticket with available payload formats.' . $suffix);
    }

    private function extractTicketPayload(array $result): array
    {
        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            return $result[0];
        }

        if (isset($result['ticket']) && is_array($result['ticket'])) {
            return $result['ticket'];
        }

        if (isset($result['data']) && is_array($result['data'])) {
            return $result['data'];
        }

        return $result;
    }

    /**
     * One page of tickets plus Halo's total (record_count).
     *
     * @param  array $clientIds  Halo client ids; empty = no client filter
     * @return array{tickets: array, record_count: int|null}
     */
    public function listTicketsPage(array $clientIds = [], array $ticketTypeIds = [], int $page = 1, int $pageSize = 20): array
    {
        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));
        sort($clientIds);

        $query = [
            'pageinate' => 'true',
            'page_size' => $pageSize,
            'page_no'   => $page,
        ];

        if (count($clientIds) === 1) {
            $query['client_id'] = $clientIds[0];
        }

        if (! empty($ticketTypeIds)) {
            $query['tickettype_id'] = implode(',', array_map('intval', $ticketTypeIds));
        }

        $key = $this->ticketCacheKey('tickets', [$query, count($clientIds) > 1 ? $clientIds : []]);

        return Cache::remember($key, (int) config('integrations.halo.ticket_list_ttl', 60), function () use ($query, $clientIds) {
            $result = $this->request('GET', 'tickets', ['query' => $query]);
            $tickets = $this->extractList($result, ['tickets']);

            // Several clients requested: one un-filtered call, narrowed locally
            // (never loop one call per client).
            if (count($clientIds) > 1) {
                $tickets = array_values(array_filter(
                    $tickets,
                    fn (array $t) => in_array((int) ($t['client_id'] ?? $t['clientid'] ?? 0), $clientIds, true)
                ));
            }

            return [
                'tickets' => $tickets,
                'record_count' => isset($result['record_count']) ? (int) $result['record_count'] : null,
            ];
        });
    }

    /**
     * List support tickets for a Halo client, optionally constrained to ticket type IDs.
     */
    public function listTicketsForClient(int $clientId, array $ticketTypeIds = [], int $page = 1, int $pageSize = 20): array
    {
        return $this->listTicketsPage([$clientId], $ticketTypeIds, $page, $pageSize)['tickets'];
    }

    /**
     * Fetch a single ticket by ID.
     */
    public function getTicket(int $ticketId): array
    {
        $key = $this->ticketCacheKey('ticket', [$ticketId]);

        return Cache::remember($key, (int) config('integrations.halo.ticket_ttl', 15), function () use ($ticketId) {
            $result = $this->request('GET', 'tickets/' . $ticketId);

            if (isset($result['ticket']) && is_array($result['ticket'])) {
                return $result['ticket'];
            }

            if (isset($result['data']) && is_array($result['data'])) {
                return $result['data'];
            }

            return $result;
        });
    }

    /**
     * Fetch ticket communications/actions from Halo.
     */
    public function getTicketActions(int $ticketId): array
    {
        $endpoints = [
            'tickets/' . $ticketId . '/actions',
            'actions',
            'action',
        ];

        $lastRejection = null;

        foreach ($endpoints as $endpoint) {
            $query = [
                'ticket_id' => $ticketId,
                'count' => 200,
                'excludeprivate' => 'true',
                'excludesys' => 'true',
                'includehtmlnote' => 'true',
            ];

            try {
                $result = $this->request('GET', $endpoint, [
                    'query' => $query,
                ]);

                $actions = $result['actions']
                    ?? $result['ticket_actions']
                    ?? $result['data']
                    ?? $result['Results']
                    ?? (array_is_list($result) ? $result : []);

                if (is_array($actions)) {
                    return array_values(array_filter($actions, 'is_array'));
                }
            } catch (IntegrationApiException $exception) {
                // Only "endpoint does not exist / rejects this" moves on to
                // the next candidate; transient failures surface to the caller.
                if (! $exception->isRequestRejected()) {
                    throw $exception;
                }
                $lastRejection = $exception;
                Log::warning('Halo ticket action endpoint rejected.', [
                    'ticket_id' => $ticketId,
                    'endpoint' => $endpoint,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($lastRejection) {
            throw $lastRejection;
        }

        return [];
    }

    /**
     * Add an action/note to a ticket.
     */
    public function createTicketAction(
        int $ticketId,
        string $message,
        string $outcome = 'Client-Responded',
        ?string $who = null,
        bool $sendEmail = false,
        array $extraFields = []
    ): array {
        $author = trim((string) $who);
        $timestamp = gmdate('Y-m-d\TH:i:s\Z');
        $effectiveAuthor = $author !== '' ? $author : 'Client';
        $payloads = [
            [array_merge([
                'outcome' => $outcome,
                'ticket_id' => $ticketId,
                'datetime' => $timestamp,
                'last_updated' => $timestamp,
                'note' => $message,
                'Who' => $effectiveAuthor,
            ], $extraFields)],
            [array_merge([
                'ticket_id' => $ticketId,
                'note' => $message,
                'outcome' => $outcome,
                'who' => $effectiveAuthor,
                'hiddenfromuser' => false,
                'sendemail' => $sendEmail,
            ], $extraFields)],
        ];

        $lastError = null;
        foreach ($payloads as $requestPayload) {
            try {
                $result = $this->request('POST', 'Actions', [
                    'content_type' => 'application/json-patch+json',
                    'body' => json_encode($requestPayload, JSON_UNESCAPED_SLASHES),
                ]);
                $this->bumpTicketCache();

                $action = $this->extractActionPayload($result);
                if (! empty($action)) {
                    return $action;
                }

                return $result;
            } catch (IntegrationApiException $exception) {
                if (! $exception->isRequestRejected()) {
                    throw $exception;
                }
                $lastError = $exception->getMessage();
                Log::warning('Halo rejected ticket action payload shape.', [
                    'ticket_id' => $ticketId,
                    'wrapped' => true,
                    'error' => $lastError,
                ]);
            }
        }

        $suffix = $lastError ? ' Last error: ' . $lastError : '';
        throw new \RuntimeException('Unable to submit reply to Halo ticket via /Actions endpoint.' . $suffix);
    }

    private function extractActionPayload(array $result): array
    {
        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            return $result[0];
        }

        if (isset($result['action']) && is_array($result['action'])) {
            return $result['action'];
        }

        if (isset($result['data']) && is_array($result['data'])) {
            return $result['data'];
        }

        if (isset($result['id']) || isset($result['Id'])) {
            return $result;
        }

        return [];
    }

    public function updateTicketStatus(int $ticketId, int $statusId): array
    {
        $payloads = [
            ['id' => $ticketId, 'status_id' => $statusId],
            ['id' => $ticketId, 'ticketstatus_id' => $statusId],
            ['TicketId' => $ticketId, 'StatusId' => $statusId],
            ['TicketId' => $ticketId, 'TicketStatusId' => $statusId],
        ];

        $endpoints = [
            'tickets/' . $ticketId,
            'tickets/' . $ticketId . '/status',
            'tickets',
        ];

        $lastError = null;
        foreach ($endpoints as $endpoint) {
            foreach ($payloads as $payload) {
                foreach ([false, true] as $wrapInArray) {
                    $jsonPayload = $wrapInArray ? [$payload] : $payload;

                    try {
                        $result = $this->request('POST', $endpoint, [
                            'json' => $jsonPayload,
                        ]);
                        $this->bumpTicketCache();

                        return $result;
                    } catch (IntegrationApiException $exception) {
                        // Server/transport failure: the status change may have
                        // been applied, do not hammer other shapes.
                        if (! $exception->isRequestRejected()) {
                            throw $exception;
                        }
                        $lastError = $exception->getMessage();
                    }
                }
            }
        }

        $suffix = $lastError ? ' Last error: ' . $lastError : '';
        throw new \RuntimeException('Unable to close ticket with available status payload formats.' . $suffix);
    }

    /**
     * Every asset type (GET /api/AssetType), normalised and cached 10 minutes.
     * The endpoint documents no search/paging parameters, so the whole list is
     * read in one call and filtered in the browser.
     *
     * @return array<int,array{id:int,name:string,group:string}>
     */
    public function listAssetTypes(bool $refresh = false): array
    {
        $key = 'halo_assettypes_' . sha1($this->baseUrl . '|' . (string) $this->tenant);
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 600, function () {
            $rows = $this->extractList($this->request('GET', 'assettype'), ['assettypes']);
            $types = [];
            foreach ($rows as $row) {
                $id = (int) ($row['id'] ?? $row['Id'] ?? 0);
                $name = trim((string) ($row['name'] ?? $row['Name'] ?? ''));
                if ($id <= 0 || $name === '') {
                    continue;
                }
                $types[$id] = [
                    'id' => $id,
                    'name' => $name,
                    'group' => trim((string) ($row['assetgroup_name'] ?? '')),
                ];
            }
            $types = array_values($types);
            usort($types, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

            return $types;
        });
    }

    /**
     * One asset type with its fields (GET /api/AssetType/{id}?includedetails=true),
     * cached 10 minutes.
     *
     * @return array{id:int,name:string,fields:array,keyfields:array}
     */
    public function getAssetTypeDetails(int $id, bool $refresh = false): array
    {
        $key = 'halo_assettype_' . $id . '_' . sha1($this->baseUrl . '|' . (string) $this->tenant);
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, 600, function () use ($id) {
            $raw = $this->request('GET', 'assettype/' . $id, ['query' => ['includedetails' => 'true']]);
            // Tolerate a list wrapper around the single object.
            if (isset($raw['assettypes'][0]) && is_array($raw['assettypes'][0])) {
                $raw = $raw['assettypes'][0];
            }

            return self::normalizeAssetType($raw, $id);
        });
    }

    /**
     * Reduce a Halo "Xtype" to what the mapping UI needs. Fields come from
     * field_list (Field: id, name, kind, mandatory) when present, otherwise
     * from fields (TypeInfo: field_id, field_name). Key fields are
     * keyfield_id/2/3 (+ _name).
     *
     * @return array{id:int,name:string,fields:array<int,array>,keyfields:array<int,array>}
     */
    public static function normalizeAssetType(array $raw, int $fallbackId = 0): array
    {
        $fields = [];
        foreach ((array) ($raw['field_list'] ?? []) as $f) {
            if (! is_array($f)) {
                continue;
            }
            $fid = (int) ($f['id'] ?? 0);
            $name = trim((string) ($f['name'] ?? ''));
            if ($fid > 0 && $name !== '') {
                $fields[$fid] = [
                    'id' => $fid,
                    'name' => $name,
                    'kind' => $f['kind'] ?? null,
                    'mandatory' => (bool) ($f['mandatory'] ?? false),
                    'typeinfo_id' => isset($f['typeinfo_id']) ? (int) $f['typeinfo_id'] : null,
                ];
            }
        }
        if ($fields === []) {
            foreach ((array) ($raw['fields'] ?? []) as $f) {
                if (! is_array($f)) {
                    continue;
                }
                $fid = (int) ($f['field_id'] ?? 0);
                $name = trim((string) ($f['field_name'] ?? $f['name'] ?? ''));
                if ($fid > 0 && $name !== '') {
                    $fields[$fid] = [
                        'id' => $fid,
                        'name' => $name,
                        'kind' => $f['type'] ?? null,
                        'mandatory' => false,
                        'typeinfo_id' => isset($f['typeinfo_id']) ? (int) $f['typeinfo_id'] : null,
                    ];
                }
            }
        }

        $keyfields = [];
        foreach ([1 => ['keyfield_id', 'keyfield_name'], 2 => ['keyfield2_id', 'keyfield2_name'], 3 => ['keyfield3_id', 'keyfield3_name']] as $slot => [$idKey, $nameKey]) {
            $kid = (int) ($raw[$idKey] ?? 0);
            $kname = trim((string) ($raw[$nameKey] ?? ''));
            if ($kid > 0 || $kname !== '') {
                $keyfields[] = ['slot' => $slot, 'id' => $kid, 'name' => $kname];
            }
        }

        return [
            'id' => (int) ($raw['id'] ?? $fallbackId),
            'name' => trim((string) ($raw['name'] ?? '')),
            'fields' => array_values($fields),
            'keyfields' => $keyfields,
        ];
    }

    /**
     * Fetch HaloPSA ticket types (cached 1h: reference data).
     */
    public function listTicketTypes(bool $refresh = false): array
    {
        $key = 'halo_tickettypes_' . sha1($this->baseUrl . '|' . (string) $this->tenant);
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, (int) config('integrations.halo.reference_data_ttl', 3600), function () {
            $result = $this->request('GET', 'tickettype', [
                'query' => ['count' => 200],
            ]);

            return array_values(array_filter($this->extractList($result, ['tickettypes']), 'is_array'));
        });
    }

    /**
     * Fetch HaloPSA ticket statuses (cached 1h: reference data).
     */
    public function listTicketStatuses(bool $refresh = false): array
    {
        $key = 'halo_ticketstatuses_' . sha1($this->baseUrl . '|' . (string) $this->tenant);
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, (int) config('integrations.halo.reference_data_ttl', 3600), function () {
            $result = $this->request('GET', 'status', [
                'query' => ['count' => 200],
            ]);

            return array_values(array_filter($this->extractList($result, ['statuses', 'status']), 'is_array'));
        });
    }

    // ------------------------------------------------------------------
    // Reference lists for the Settings pickers (the caller caches the normalised result)
    // Endpoints verified against the tenant swagger: GET /Priority, /SLA, /Team, /Site, /ClientContract.
    // ------------------------------------------------------------------

    /** GET /api/Priority?includedistinct=true: one row per distinct priority. @return array<int,array> */
    public function listPriorityRows(): array
    {
        return $this->extractList($this->request('GET', 'priority', ['query' => ['includedistinct' => 'true']]), ['priorities']);
    }

    /** GET /api/SLA. @return array<int,array> */
    public function listSlaRows(): array
    {
        return $this->extractList($this->request('GET', 'sla'), ['slas']);
    }

    /** GET /api/Team. @return array<int,array> */
    public function listTeamRows(): array
    {
        return $this->extractList($this->request('GET', 'team'), ['teams']);
    }

    /** GET /api/Site (active only, paged, capped). @return array<int,array> */
    public function listSiteRows(int $maxPages = 10): array
    {
        $rows = [];
        $pages = 0;
        foreach ($this->paginate('site', ['order' => 'name', 'includeinactive' => 'false'], ['sites'], 100) as $page) {
            array_push($rows, ...$page);
            if (++$pages >= $maxPages) {
                break;
            }
        }

        return $rows;
    }

    /** Halo's default lookup ids: Contract Types (Configuration > Billing > Contracts > Types) and Agreement Subtypes. */
    public const CONTRACT_TYPE_LOOKUP_ID = 28;
    public const CONTRACT_SUBTYPE_LOOKUP_ID = 76;

    /**
     * Active rows of a Halo lookup list: GET /api/Lookup?lookupid=<id>.
     *
     * @return array<int,array{id:int,name:string,prefix:string}>
     */
    public function listLookupRows(int $lookupId): array
    {
        if ($lookupId <= 0) {
            return [];
        }
        $out = [];
        foreach ($this->extractList($this->request('GET', 'lookup', ['query' => ['lookupid' => $lookupId]]), ['lookups']) as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $name = trim((string) ($row['name'] ?? ''));
            if ($id <= 0 || $name === '' || ! empty($row['inactive'])) {
                continue;
            }
            $out[$id] = ['id' => $id, 'name' => $name, 'prefix' => trim((string) ($row['prefix'] ?? $row['value2'] ?? ''))];
        }
        $out = array_values($out);
        usort($out, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $out;
    }

    /**
     * Contract types, from the Halo lookup that holds them (default lookupid 28, set in Settings > HaloPSA > Billing).
     * Only when that lookup returns nothing are the distinct contracttype / contracttype_name pairs read from
     * existing agreements (GET /ClientContract, paged, capped).
     *
     * @return array<int,array{id:int,name:string,prefix?:string}>
     */
    public function listContractTypes(?int $lookupId = null, int $maxPages = 10): array
    {
        $rows = $this->listLookupRows($lookupId ?? self::CONTRACT_TYPE_LOOKUP_ID);
        if ($rows !== []) {
            return $rows;
        }

        $types = [];
        $pages = 0;
        foreach ($this->paginate('clientcontract', ['includeinactive' => 'true'], ['contracts'], 100) as $page) {
            foreach ($page as $row) {
                $id = (int) ($row['contracttype'] ?? 0);
                $name = trim((string) ($row['contracttype_name'] ?? ''));
                if ($id > 0 && $name !== '' && ! isset($types[$id])) {
                    $types[$id] = ['id' => $id, 'name' => $name];
                }
            }
            if (++$pages >= $maxPages) {
                break;
            }
        }
        $types = array_values($types);
        usort($types, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $types;
    }

    /**
     * Agreement subtypes, from the Halo lookup that holds them (default lookupid 76, set in Settings > HaloPSA > Billing).
     * Agreement references are never listed here: they belong to the Agreement Reference rule.
     *
     * @return array<int,array{id:int,name:string,prefix:string}>
     */
    public function listContractSubtypes(?int $lookupId = null): array
    {
        return $this->listLookupRows($lookupId ?? self::CONTRACT_SUBTYPE_LOOKUP_ID);
    }

    // ------------------------------------------------------------------
    // Items, subscriptions (SoftwareLicence), recurring invoices
    // Field names come from the tenant swagger (docs/review/16-halo-subscriptions-swagger-facts.md).
    // ------------------------------------------------------------------

    /** Marker DomainDash writes into a subscription's notes: the idempotency key used to find it again. */
    public const SUBSCRIPTION_MARKER = '[[DOMAINDASH-SVC:%s]]';

    private function tenantKey(): string
    {
        return sha1($this->baseUrl . '|' . (string) $this->tenant);
    }

    /**
     * GET /api/Item?search=..&pageinate=true&page_size&page_no&includeinactive, normalised and cached
     * (integrations.halo.item_search_ttl, default 60 s) per query/page.
     *
     * @return array{items:array<int,array>,total:int,page:int,has_more:bool}
     */
    public function searchItems(string $search = '', bool $includeInactive = false, int $page = 1, int $pageSize = 25, bool $refresh = false): array
    {
        $search = trim($search);
        $page = max(1, $page);
        $pageSize = max(1, min(100, $pageSize));
        $key = 'halo_items_' . $this->tenantKey() . '_' . sha1(json_encode([$search, $includeInactive, $page, $pageSize]));
        if ($refresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, (int) config('integrations.halo.item_search_ttl', 60), function () use ($search, $includeInactive, $page, $pageSize) {
            $query = [
                'pageinate' => 'true',
                'page_size' => $pageSize,
                'page_no' => $page,
                'order' => 'name',
                'includeinactive' => $includeInactive ? 'true' : 'false',
            ];
            if ($search !== '') {
                $query['search'] = $search;
            }

            $result = $this->request('GET', 'item', ['query' => $query]);
            $rows = $this->extractList($result, ['items']);
            $total = isset($result['record_count']) ? (int) $result['record_count'] : count($rows);
            $items = array_values(array_filter(array_map([self::class, 'normalizeItem'], $rows)));

            return [
                'items' => $items,
                'total' => $total,
                'page' => $page,
                'has_more' => count($rows) >= $pageSize && ($page * $pageSize) < $total,
            ];
        });
    }

    /** GET /api/Item/{id}, normalised (null when Halo returns nothing usable). */
    public function getItem(int $itemId): ?array
    {
        return self::normalizeItem($this->request('GET', 'item/' . $itemId));
    }

    /**
     * Find one item by id without depending on GET /api/Item/{id}, which some Halo API applications may not call
     * (HTTP 403 when the agent cannot view single Items). The list/search endpoint the picker uses is tried first
     * (pass the item name as $hint), then GET /api/Item/{id}. A refused single GET raises an actionable message.
     */
    public function resolveItem(int $itemId, ?string $hint = null): ?array
    {
        $hint = trim((string) $hint);
        if ($hint !== '') {
            for ($page = 1; $page <= 3; $page++) {
                try {
                    $found = $this->searchItems($hint, true, $page, 100);
                } catch (IntegrationApiException $e) {
                    break;
                }
                foreach ($found['items'] as $item) {
                    if ($item['id'] === $itemId) {
                        return $item;
                    }
                }
                if (! $found['has_more']) {
                    break;
                }
            }
        }

        try {
            return $this->getItem($itemId);
        } catch (IntegrationApiException $e) {
            if ($e->status === 404) {
                return null;
            }
            if ($e->status === 403) {
                throw new IntegrationApiException(self::ITEM_FORBIDDEN_MESSAGE, 'halo', 403, null, false, null, $e);
            }
            throw $e;
        }
    }

    public const ITEM_FORBIDDEN_MESSAGE = 'HaloPSA refused to read this item (HTTP 403 Forbidden). In HaloPSA, give the agent used by the DomainDash API application permission to view Items, then try again.';

    /**
     * Only what the UI needs: id, name, code (first of internalreference / externalreference / supplier_part_code /
     * qbosku), price (baseprice), recurring price, cost, recurring flag (isrecurringitem), group.
     */
    public static function normalizeItem(array $row): ?array
    {
        $id = (int) ($row['id'] ?? $row['Id'] ?? 0);
        $name = trim((string) ($row['name'] ?? ''));
        if ($id <= 0 || $name === '') {
            return null;
        }

        $code = '';
        foreach (['internalreference', 'externalreference', 'supplier_part_code', 'qbosku'] as $field) {
            if (isset($row[$field]) && trim((string) $row[$field]) !== '') {
                $code = trim((string) $row[$field]);
                break;
            }
        }
        $num = fn ($v) => is_numeric($v) ? round((float) $v, 2) : null;

        return [
            'id' => $id,
            'name' => $name,
            'code' => $code,
            'price' => $num($row['baseprice'] ?? null),
            'recurring_price' => $num($row['recurringprice'] ?? null),
            'cost' => $num($row['costprice'] ?? null),
            'recurring_cost' => $num($row['recurringcost'] ?? null),
            'recurring' => (bool) ($row['isrecurringitem'] ?? false),
            'group' => trim((string) ($row['assetgroup_name'] ?? '')),
            'inactive' => (bool) ($row['inactive'] ?? false),
        ];
    }

    /**
     * Subscriptions of a client (GET /api/SoftwareLicence?client_id=..&includeinactive=true).
     *
     * @return array<int,array>
     */
    public function listSubscriptions(int $clientId, ?string $search = null): array
    {
        $query = ['client_id' => $clientId, 'includeinactive' => 'true'];
        if ($search !== null && $search !== '') {
            $query['search'] = $search;
        }

        return $this->paginateAll('softwarelicence', $query, ['licences', 'softwarelicences']);
    }

    /** GET /api/SoftwareLicence/{id}; null when it does not exist (404). */
    public function getSubscription(int $id): ?array
    {
        try {
            $row = $this->request('GET', 'softwarelicence/' . $id);
        } catch (IntegrationApiException $e) {
            if ($e->status === 404) {
                return null;
            }
            throw $e;
        }

        return isset($row['id']) ? $row : null;
    }

    /** Find a subscription by DomainDash's marker in its notes (idempotency key). */
    public function findSubscriptionByMarker(int $clientId, string $vocusServiceId): ?array
    {
        $marker = sprintf(self::SUBSCRIPTION_MARKER, $vocusServiceId);
        foreach ($this->listSubscriptions($clientId, $vocusServiceId) as $row) {
            if (str_contains((string) ($row['notes'] ?? ''), $marker)) {
                return $row;
            }
        }

        return null;
    }

    /** POST /api/SoftwareLicence (array body, no id = create). Sent once. */
    public function createSubscription(array $data): array
    {
        $result = $this->request('POST', 'softwarelicence', ['json' => [$data]]);

        return self::firstRow($result);
    }

    /** POST /api/SoftwareLicence with the id in the object = update. */
    public function updateSubscription(int $id, array $data): array
    {
        $result = $this->request('POST', 'softwarelicence', ['json' => [array_merge(['id' => $id], $data)]]);

        return self::firstRow($result);
    }

    /**
     * Recurring invoices of a client (GET /api/RecurringInvoice?client_id=..&includelines=..), optionally of one
     * contract. Normalised for pickers; raw lines kept under 'lines' only when requested.
     *
     * @return array<int,array{id:int,name:string,contract_id:?int,contract_ref:string,client_id:?int,lines:array}>
     */
    public function listClientRecurringInvoices(int $clientId, ?int $contractId = null, bool $withLines = false): array
    {
        $query = ['client_id' => $clientId, 'includelines' => $withLines ? 'true' : 'false'];
        if ($contractId) {
            $query['contract_id'] = $contractId;
        }

        $out = [];
        foreach ($this->paginateAll('recurringinvoice', $query, ['invoices']) as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => trim((string) ($row['name'] ?? '')) ?: ('Recurring invoice #' . $id),
                'contract_id' => isset($row['contract_id']) ? (int) $row['contract_id'] : null,
                'contract_ref' => trim((string) ($row['contract_ref'] ?? '')),
                'client_id' => isset($row['client_id']) ? (int) $row['client_id'] : null,
                'lines' => $withLines && is_array($row['lines'] ?? null) ? $row['lines'] : [],
            ];
        }

        return $out;
    }

    /**
     * The client's agreements (GET /api/ClientContract?client_id=..&contract_type=..&contract_sub_type=..), active only.
     * ContractHeader_List fields: id, ref, contracttype (id), contracttype_name, subtype (id), active. The type and
     * subtype are also filtered here, so the result is right even if a tenant ignores the query parameters.
     *
     * @return array<int,array{id:int,ref:string,type_id:?int,type_name:string,subtype_id:?int,active:bool}>
     */
    public function listClientContracts(int $clientId, ?int $contractTypeId = null, ?int $contractSubtypeId = null): array
    {
        $query = ['client_id' => $clientId, 'includeinactive' => 'false'];
        if ($contractTypeId) {
            $query['contract_type'] = $contractTypeId;
        }
        if ($contractSubtypeId) {
            $query['contract_sub_type'] = $contractSubtypeId;
        }

        $out = [];
        foreach ($this->paginateAll('clientcontract', $query, ['contracts']) as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'ref' => trim((string) ($row['ref'] ?? '')),
                'type_id' => isset($row['contracttype']) ? (int) $row['contracttype'] : null,
                'type_name' => trim((string) ($row['contracttype_name'] ?? '')),
                'subtype_id' => isset($row['subtype']) && (int) $row['subtype'] > 0 ? (int) $row['subtype'] : null,
                'active' => (bool) ($row['active'] ?? true),
            ];
        }

        return array_values(array_filter($out, fn ($c) => $c['active']
            && (! $contractTypeId || $c['type_id'] === $contractTypeId)
            && (! $contractSubtypeId || $c['subtype_id'] === $contractSubtypeId)));
    }

    /**
     * The client's reference in Halo (Area.ref of GET /api/Client/{id}), cached for the reference-data TTL. Used for the
     * {client_code} placeholder. Empty when Halo has none.
     */
    public function clientReference(int $clientId): string
    {
        return (string) Cache::remember('halo_client_ref:' . $this->tenantKey() . ':' . $clientId, (int) config('integrations.halo.reference_data_ttl', 3600), function () use ($clientId) {
            return trim((string) ($this->getClient($clientId)['ref'] ?? ''));
        });
    }

    /** POST /api/RecurringInvoice/Lines: add lines (array of InvoiceDetail with recurring_invoice_id). Sent once. */
    public function addRecurringInvoiceLine(int $recurringInvoiceId, array $line): array
    {
        $result = $this->request('POST', 'recurringinvoice/lines', [
            'json' => [array_merge($line, ['recurring_invoice_id' => $recurringInvoiceId])],
        ]);

        return self::firstRow($result);
    }

    /** POST /api/RecurringInvoice/updatelines: update existing lines (InvoiceDetail with id). Sent once. */
    public function updateRecurringInvoiceLine(int $recurringInvoiceId, int $lineId, array $line): array
    {
        $result = $this->request('POST', 'recurringinvoice/updatelines', [
            'json' => [array_merge($line, ['id' => $lineId, 'recurring_invoice_id' => $recurringInvoiceId])],
        ]);

        return self::firstRow($result);
    }

    /** Lines of one recurring invoice (GET /api/RecurringInvoice/{id}?includedetails=true). */
    public function getRecurringInvoiceLines(int $recurringInvoiceId): array
    {
        $row = $this->request('GET', 'recurringinvoice/' . $recurringInvoiceId, ['query' => ['includedetails' => 'true']]);

        return array_values(array_filter((array) ($row['lines'] ?? []), 'is_array'));
    }

    /** Halo POSTs answer with the saved object or a list of them. */
    private static function firstRow(array $result): array
    {
        if (array_is_list($result) && isset($result[0]) && is_array($result[0])) {
            return $result[0];
        }

        return $result;
    }
}
