<?php

namespace App\Services\Microsoft\Licensing;

use App\Models\Setting;
use App\Services\Microsoft\Partner\PartnerSettings;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delegated ("app + user", secure application model) access to the customer tenants for licensing.
 *
 * 1. A partner administrator signs in ONCE against the PARTNER tenant (authorization code + PKCE, S256) to the
 *    multi-tenant Partner app. The refresh token is stored encrypted (Setting values are encrypted at rest) and is
 *    rotated every time Microsoft returns a new one.
 * 2. For each customer tenant the refresh token is redeemed against that tenant's token endpoint
 *    (https://login.microsoftonline.com/{customerTenantId}/oauth2/v2.0/token, scope https://graph.microsoft.com/.default
 *    offline_access). That only works when the customer consented to the app AND the partner user holds a GDAP role
 *    (Global Reader) for the customer.
 *
 * The tenant-wide admin consent URL for a customer is built here too (docs/microsoft-partner-connection.md).
 * state and the PKCE verifier live only in the server-side session and are single use. Tokens are never logged,
 * audited or put in an exception message.
 */
class LicensingAuth
{
    public const KEY = 'microsoft_partner_auth';
    public const AUTHORITY = 'https://login.microsoftonline.com';
    public const SESSION_KEY = 'm365_oauth_flows';
    public const GRAPH_SCOPES = ['LicenseAssignment.Read.All', 'User.Read.All'];
    public const FLOW_TTL = 600;

    private const MAX_FLOWS = 5;

    // ---- stored state -----------------------------------------------------------------------------------------

    /** @return array{refresh_token:string,authorised_name:string,authorised_upn:string,authorised_at:?string,rotated_at:?string} */
    public static function state(): array
    {
        return array_merge([
            'refresh_token' => '', 'authorised_name' => '', 'authorised_upn' => '', 'authorised_at' => null, 'rotated_at' => null,
        ], (array) Setting::get(self::KEY, []));
    }

    public static function isAuthorised(): bool
    {
        return self::state()['refresh_token'] !== '';
    }

    /** Non-secret view for the settings page. */
    public static function status(): array
    {
        $s = self::state();

        return [
            'authorised' => $s['refresh_token'] !== '',
            'name' => $s['authorised_name'],
            'upn' => $s['authorised_upn'],
            'authorised_at' => $s['authorised_at'] ? \Illuminate\Support\Carbon::parse($s['authorised_at']) : null,
            'rotated_at' => $s['rotated_at'] ? \Illuminate\Support\Carbon::parse($s['rotated_at']) : null,
        ];
    }

    public static function redirectUri(): string
    {
        return (\App\Support\Security\UrlHardening::rootUrl() ?: rtrim((string) config('app.url'), '/')).'/admin/settings/microsoft-partner/callback';
    }

    /** The delegated Graph scopes as requested at sign-in. */
    public static function scopeString(): string
    {
        return 'openid profile offline_access '.implode(' ', array_map(fn ($s) => 'https://graph.microsoft.com/'.$s, self::GRAPH_SCOPES));
    }

    public function disconnect(): void
    {
        // Under the rotation lock, so an in-flight redemption cannot write a rotated token back afterwards.
        Cache::lock('m365-refresh-token', 60)->block(30, function () {
            Setting::put(self::KEY, ['refresh_token' => '', 'authorised_name' => '', 'authorised_upn' => '', 'authorised_at' => null, 'rotated_at' => null]);
            $this->forgetTokens();
        });
    }

    // ---- authorise (partner tenant, authorization code + PKCE) --------------------------------------------------

    /** Start the sign-in. Returns the Microsoft authorize URL. */
    public function beginAuthorise(Session $session): string
    {
        $this->requireApp();

        $verifier = self::b64url(random_bytes(64));
        $state = $this->rememberFlow($session, ['kind' => 'authorise', 'verifier' => $verifier, 'nonce' => $nonce = Str::random(40)]);

        return self::AUTHORITY.'/'.PartnerSettings::partnerTenantId().'/oauth2/v2.0/authorize?'.http_build_query([
            'client_id' => PartnerSettings::clientId(),
            'response_type' => 'code',
            'redirect_uri' => self::redirectUri(),
            'response_mode' => 'query',
            'scope' => self::scopeString(),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::b64url(hash('sha256', $verifier, true)),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Finish the sign-in: check state, redeem the code, check the ID token and store the encrypted refresh token.
     *
     * @return array{name:string,upn:string}
     *
     * @throws LicensingException
     */
    public function completeAuthorise(Session $session, ?string $code, ?string $state): array
    {
        $flow = $this->pullFlow($session, $state, 'authorise');
        if (! is_string($code) || $code === '' || strlen($code) > 4096) {
            throw new LicensingException('Microsoft did not return an authorisation code.', 'bad_response');
        }
        $this->requireApp();

        $response = $this->postToken(PartnerSettings::partnerTenantId(), [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::redirectUri(),
            'code_verifier' => $flow['verifier'],
            'scope' => self::scopeString(),
        ]);

        $refresh = $response->json('refresh_token');
        if (! is_string($refresh) || $refresh === '') {
            throw new LicensingException('Microsoft did not return a refresh token. Check that offline_access is granted to the app.', 'bad_response');
        }

        $claims = $this->idTokenClaims((string) $response->json('id_token'), $flow['nonce']);

        Cache::lock('m365-refresh-token', 60)->block(30, function () use ($refresh, $claims) {
            Setting::put(self::KEY, [
                'refresh_token' => $refresh,
                'authorised_name' => $claims['name'],
                'authorised_upn' => $claims['upn'],
                'authorised_at' => now()->toIso8601String(),
                'rotated_at' => now()->toIso8601String(),
            ]);
            $this->forgetTokens();
        });

        return ['name' => $claims['name'], 'upn' => $claims['upn']];
    }

    // ---- tenant-wide admin consent -----------------------------------------------------------------------------

    /** Microsoft's tenant-wide admin consent URL for one customer tenant (state is single use, bound to that tenant). */
    public function beginConsent(Session $session, string $tenantId): string
    {
        $tenantId = strtolower(trim($tenantId));
        if (! PartnerSettings::isGuid($tenantId)) {
            throw new LicensingException('The tenant ID is not a valid GUID.', 'invalid_tenant');
        }
        $this->requireApp(false);

        $state = $this->rememberFlow($session, ['kind' => 'consent', 'tenant_id' => $tenantId]);

        return self::AUTHORITY.'/'.$tenantId.'/adminconsent?'.http_build_query([
            'client_id' => PartnerSettings::clientId(),
            'redirect_uri' => self::redirectUri(),
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Validate the consent callback. Returns the tenant id the consent was recorded for.
     *
     * @throws LicensingException consent_required when the admin declined or Microsoft reported an error
     */
    public function completeConsent(Session $session, ?string $state, ?string $tenant, ?string $adminConsent, ?string $error): string
    {
        $flow = $this->pullFlow($session, $state, 'consent');

        if ($error !== null && $error !== '') {
            throw new LicensingException('Consent was not granted ('.preg_replace('/[^A-Za-z0-9_]/', '', mb_substr($error, 0, 64)).').', 'consent_required');
        }
        $tenant = strtolower(trim((string) $tenant));
        if (! PartnerSettings::isGuid($tenant) || $tenant !== $flow['tenant_id']) {
            throw new LicensingException('The consent answer was for a different tenant than the one requested.', 'invalid_tenant');
        }
        if (strtolower((string) $adminConsent) !== 'true') {
            throw new LicensingException('Consent was not granted.', 'consent_required');
        }

        return $tenant;
    }

    // ---- per-customer-tenant access token ------------------------------------------------------------------------

    /**
     * An access token for Microsoft Graph in the customer tenant, from the stored refresh token. Cached (encrypted)
     * until shortly before expiry. The refresh token is replaced whenever Microsoft returns a new one.
     *
     * @throws LicensingException
     */
    public function accessTokenFor(string $tenantId, bool $fresh = false): string
    {
        $tenantId = strtolower(trim($tenantId));
        if (! PartnerSettings::isGuid($tenantId)) {
            throw new LicensingException('The customer tenant ID is not a valid GUID.', 'invalid_tenant');
        }
        if (! self::isAuthorised()) {
            throw new LicensingException('Microsoft 365 licensing is not authorised. A partner administrator must authorise it in Settings > Microsoft Partner > Licensing.', 'not_authorised');
        }
        $this->requireApp();

        $key = $this->cacheKey($tenantId);
        if (! $fresh) {
            try {
                $cached = Cache::get($key);
                if (is_string($cached) && $cached !== '') {
                    return Crypt::decryptString($cached);
                }
            } catch (Throwable) {
                // unreadable cache entry: redeem again
            }
        }

        // One redemption at a time: every redemption can rotate the refresh token, and a stale one must never be reused.
        return Cache::lock('m365-refresh-token', 60)->block(30, function () use ($tenantId, $key, $fresh) {
            // Another caller may have redeemed while we waited for the lock.
            if (! $fresh) {
                try {
                    $cached = Cache::get($key);
                    if (is_string($cached) && $cached !== '') {
                        return Crypt::decryptString($cached);
                    }
                } catch (Throwable) {
                    // unreadable: redeem below
                }
            }

            $refresh = self::state()['refresh_token'];
            if ($refresh === '') {
                throw new LicensingException('Microsoft 365 licensing is not authorised.', 'not_authorised');
            }

            $response = $this->postToken($tenantId, [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refresh,
                'scope' => 'https://graph.microsoft.com/.default offline_access',
            ], true);

            $token = $response->json('access_token');
            if (! is_string($token) || $token === '') {
                throw new LicensingException('Microsoft did not return an access token.', 'bad_response');
            }

            $new = $response->json('refresh_token');
            $state = self::state();
            if ($state['refresh_token'] !== $refresh) {
                // Disconnected or re-authorised meanwhile: discard this token and the rotated one.
                throw new LicensingException('Microsoft 365 licensing authorisation changed; try again.', 'reauthorise_required');
            }
            if (is_string($new) && $new !== '' && ! hash_equals($refresh, $new)) {
                $state['refresh_token'] = $new;
                $state['rotated_at'] = now()->toIso8601String();
                Setting::put(self::KEY, $state);
            }

            $ttl = max(60, min(3600, (int) $response->json('expires_in', 3600)) - 120);
            Cache::put($key, Crypt::encryptString($token), now()->addSeconds($ttl));

            return $token;
        });
    }

    public function forgetToken(string $tenantId): void
    {
        Cache::forget($this->cacheKey(strtolower($tenantId)));
    }

    private function forgetTokens(): void
    {
        // Tokens are keyed by tenant and by the authorisation time, so a new authorisation can never reuse them;
        // old entries expire on their own. Nothing to enumerate.
    }

    // ---- internals --------------------------------------------------------------------------------------------

    /** @throws LicensingException */
    private function postToken(string $tenantSegment, array $params, bool $perTenant = false): Response
    {
        try {
            $response = Http::asForm()->withoutRedirecting()->timeout(15)->acceptJson()
                ->post(self::AUTHORITY.'/'.$tenantSegment.'/oauth2/v2.0/token', [
                    'client_id' => PartnerSettings::clientId(),
                    'client_secret' => PartnerSettings::clientSecret(),
                ] + $params);
        } catch (Throwable $e) {
            throw new LicensingException('Microsoft sign-in could not be reached ('.class_basename($e).').', 'unreachable');
        }

        if (! $response->successful()) {
            throw self::tokenError($response, $perTenant);
        }

        return $response;
    }

    /** Map Microsoft's token error to an operator-safe message and a reason the sync records. */
    public static function tokenError(Response $response, bool $perTenant): LicensingException
    {
        $status = $response->status();
        $error = preg_replace('/[^A-Za-z0-9_]/', '', (string) $response->json('error', '')) ?: null;
        $description = (string) $response->json('error_description', '');
        $aadsts = preg_match('/AADSTS\d{3,7}/', $description, $m) ? $m[0] : null;

        if ($status === 429) {
            return new LicensingException('Microsoft is throttling requests; try again later.', 'throttled', 429, self::retryAfter($response), $aadsts);
        }

        [$reason, $hint] = match (true) {
            // Customer has not consented to the app (or the app has no service principal in that tenant yet).
            in_array($aadsts, ['AADSTS65001', 'AADSTS90094', 'AADSTS700016', 'AADSTS500011'], true) => $perTenant
                ? ['consent_required', 'This customer has not granted consent to the app. Use "Grant consent" for this tenant.']
                : ['consent_required', 'The app has not been consented in this tenant.'],
            // The partner user does not exist in / cannot access the customer tenant: no active GDAP relationship or role assignment.
            in_array($aadsts, ['AADSTS50020', 'AADSTS50177', 'AADSTS50034', 'AADSTS90072'], true) => ['no_gdap_role', 'The authorised partner account has no access to this customer. Check the GDAP relationship is active and its security group (with the Global Reader role) contains that account.'],
            in_array($aadsts, ['AADSTS50076', 'AADSTS50079', 'AADSTS50074', 'AADSTS53003', 'AADSTS530032'], true) => ['mfa_required', 'This customer tenant requires multi-factor authentication or blocked the sign-in by policy. Re-authorise with a partner account that completes MFA.'],
            in_array($aadsts, ['AADSTS700082', 'AADSTS70008', 'AADSTS50173', 'AADSTS700084'], true) || $error === 'invalid_grant' => ['reauthorise_required', 'The partner authorisation expired or was revoked. Re-authorise in Settings > Microsoft Partner > Licensing.'],
            in_array($aadsts, ['AADSTS7000215', 'AADSTS7000222'], true) || $error === 'invalid_client' => ['reauthorise_required', 'The app client secret was rejected or has expired. Update it in Settings > Microsoft Partner > Connection.'],
            default => ['graph_error', 'Check the app registration and the GDAP relationship.'],
        };

        return new LicensingException(
            'Microsoft refused to issue a token'.($aadsts ? " ({$aadsts})" : ($error ? " ({$error})" : '')).". {$hint}",
            $reason,
            $status,
            null,
            $aadsts,
        );
    }

    public static function retryAfter(Response $response): ?int
    {
        $v = trim((string) $response->header('Retry-After'));

        return ctype_digit($v) ? min((int) $v, 86400) : null;
    }

    /** @return array{name:string,upn:string} */
    private function idTokenClaims(string $jwt, string $nonce): array
    {
        // The ID token came straight from the token endpoint over TLS, so (OIDC Core 3.1.3.7) its signature need not be
        // verified; the claims that matter for this use are still checked.
        $parts = explode('.', $jwt);
        $claims = count($parts) === 3 ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/'), false), true) : null;
        if (! is_array($claims)) {
            throw new LicensingException('Microsoft returned an unreadable identity token.', 'bad_response');
        }
        if (strtolower((string) ($claims['tid'] ?? '')) !== PartnerSettings::partnerTenantId()) {
            throw new LicensingException('The account that signed in does not belong to the partner tenant. Sign in with a partner administrator account.', 'invalid_tenant');
        }
        if (strtolower((string) ($claims['aud'] ?? '')) !== PartnerSettings::clientId()) {
            throw new LicensingException('The identity token was issued for a different application.', 'bad_response');
        }
        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw new LicensingException('The sign-in could not be verified (nonce mismatch).', 'bad_response');
        }

        $clean = fn ($v) => mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $v) ?? ''), 0, 200);

        return [
            'name' => $clean($claims['name'] ?? ''),
            'upn' => $clean($claims['preferred_username'] ?? $claims['upn'] ?? $claims['email'] ?? ''),
        ];
    }

    /** @throws LicensingException */
    private function requireApp(bool $needSecret = true): void
    {
        if (! PartnerSettings::isGuid(PartnerSettings::partnerTenantId()) || ! PartnerSettings::isGuid(PartnerSettings::clientId())) {
            throw new LicensingException('Save the partner tenant ID and application ID first (Settings > Microsoft Partner > Connection).', 'not_authorised');
        }
        if ($needSecret && PartnerSettings::clientSecret() === '') {
            throw new LicensingException('Save the client secret first (Settings > Microsoft Partner > Connection).', 'not_authorised');
        }
    }

    private function rememberFlow(Session $session, array $flow): string
    {
        $state = Str::random(48);
        $flows = array_filter((array) $session->get(self::SESSION_KEY, []), fn ($f) => is_array($f) && time() - (int) ($f['created_at'] ?? 0) <= self::FLOW_TTL);
        $flows = array_slice($flows, -(self::MAX_FLOWS - 1), null, true);
        $flows[$state] = $flow + ['created_at' => time()];
        $session->put(self::SESSION_KEY, $flows);

        return $state;
    }

    /** Which kind of flow a callback state belongs to ('authorise' | 'consent'), without consuming it. */
    public function flowKind(Session $session, ?string $state): ?string
    {
        if (! is_string($state) || $state === '' || strlen($state) > 128) {
            return null;
        }
        foreach ((array) $session->get(self::SESSION_KEY, []) as $known => $flow) {
            if (is_array($flow) && hash_equals((string) $known, $state)) {
                return is_string($flow['kind'] ?? null) ? $flow['kind'] : null;
            }
        }

        return null;
    }

    /** Single use: the flow is removed whatever happens next. */
    private function pullFlow(Session $session, ?string $state, string $kind): array
    {
        $flows = (array) $session->get(self::SESSION_KEY, []);
        $flow = null;
        if (is_string($state) && $state !== '' && strlen($state) <= 128) {
            foreach ($flows as $known => $candidate) {
                if (hash_equals((string) $known, $state)) {
                    $flow = $candidate;
                    unset($flows[$known]);
                    break;
                }
            }
        }
        $session->put(self::SESSION_KEY, $flows);

        if (! is_array($flow)) {
            throw new LicensingException('The sign-in session expired or was already used. Please start again.', 'bad_response');
        }
        if (time() - (int) ($flow['created_at'] ?? 0) > self::FLOW_TTL) {
            throw new LicensingException('The sign-in session expired. Please start again.', 'bad_response');
        }
        if (($flow['kind'] ?? null) !== $kind) {
            throw new LicensingException('The sign-in answer did not match the request. Please start again.', 'bad_response');
        }

        return $flow;
    }

    private function cacheKey(string $tenantId): string
    {
        $s = self::state();

        return 'm365-token:'.hash('sha256', $tenantId.'|'.PartnerSettings::clientId().'|'.PartnerSettings::clientSecret().'|'.($s['authorised_at'] ?? ''));
    }

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
