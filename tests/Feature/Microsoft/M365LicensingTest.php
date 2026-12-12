<?php

namespace Tests\Feature\Microsoft;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\M365BillingLink;
use App\Models\M365Subscription;
use App\Models\M365TenantState;
use App\Models\M365UserLicense;
use App\Models\Setting;
use App\Models\User;
use App\Services\Microsoft\Licensing\LicensingAuth;
use App\Services\Microsoft\Licensing\LicensingException;
use App\Services\Microsoft\Licensing\M365Billing;
use App\Services\Microsoft\Licensing\M365ProductNames;
use App\Services\Microsoft\Licensing\M365Sync;
use App\Services\Microsoft\Partner\PartnerSettings;
use App\Support\Security\StaffPermissions;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeCredential;
use Tests\TestCase;

/** Microsoft 365 licensing: authorise (PKCE), per-tenant tokens, consent, sync, UI isolation and Halo billing. Http::fake everywhere. */
class M365LicensingTest extends TestCase
{
    use RefreshDatabase;

    private const PARTNER = 'dddddddd-1111-2222-3333-444444444444';
    private const APP = 'eeeeeeee-1111-2222-3333-444444444444';
    private const T1 = '11111111-0000-4000-8000-000000000001';
    private const T2 = '22222222-0000-4000-8000-000000000002';
    private const SKU_BP = 'cbdc14ab-d96c-4c30-b9f4-6ada7cdc1d46';
    private const SKU_E3 = '05e9a617-0261-4cee-bb44-138d3ef5d965';

    private string $appSecret;
    private string $refresh;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['app.url' => 'https://dash.example.test']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        M365ProductNames::forget();

        $this->appSecret = FakeCredential::secret('app');
        $this->refresh = FakeCredential::secret('refresh');
        Setting::put(PartnerSettings::KEY, [
            'partner_tenant_id' => self::PARTNER, 'client_id' => self::APP, 'client_secret' => $this->appSecret,
            'source' => PartnerSettings::SOURCE_DELEGATED,
        ]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
    }

    // ---- helpers -----------------------------------------------------------------------------------------

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function tech(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Technician');

        return $u;
    }

    private function customer(Client $client, bool $permission = true): User
    {
        $u = User::factory()->create();
        $u->assignRole('Customer');
        if (! $permission) {
            $u->roles->first()->revokePermissionTo('m365.view');
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
        $u->clients()->attach($client->id);

        return $u;
    }

    private function authorised(): void
    {
        Setting::put(LicensingAuth::KEY, [
            'refresh_token' => $this->refresh, 'authorised_name' => 'Pat Partner', 'authorised_upn' => 'pat@partner.example',
            'authorised_at' => now()->toIso8601String(), 'rotated_at' => null,
        ]);
    }

    private function client(string $name = 'Acme', ?string $tenant = self::T1): Client
    {
        return Client::create(['business_name' => $name, 'microsoft_tenant_id' => $tenant, 'halopsa_reference' => '42']);
    }

    private function jwt(array $claims): string
    {
        $b = fn ($v) => rtrim(strtr(base64_encode(json_encode($v)), '+/', '-_'), '=');

        return $b(['alg' => 'none']).'.'.$b($claims).'.sig';
    }

    private function sku(string $id, string $part, int $enabled, int $consumed, array $extra = []): array
    {
        return $extra + ['skuId' => $id, 'skuPartNumber' => $part, 'appliesTo' => 'User', 'capabilityStatus' => 'Enabled',
            'prepaidUnits' => ['enabled' => $enabled, 'suspended' => 0, 'warning' => 0], 'consumedUnits' => $consumed];
    }

    private function fakeTenant(string $tenant, array $skus, array $users, ?string $newRefresh = null): array
    {
        return [
            "login.microsoftonline.com/{$tenant}/oauth2/v2.0/token" => Http::response(array_filter(['access_token' => 'at-'.$tenant, 'expires_in' => 3600, 'refresh_token' => $newRefresh])),
            'graph.microsoft.com/v1.0/subscribedSkus*' => Http::response(['value' => $skus]),
            'graph.microsoft.com/v1.0/users*' => Http::response(['value' => $users]),
        ];
    }

    private function seedData(Client $c, array $overrides = []): void
    {
        M365Subscription::create(['client_id' => $c->id, 'tenant_id' => self::T1, 'sku_id' => self::SKU_BP, 'sku_part_number' => 'SPB', 'friendly_name' => 'Microsoft 365 Business Premium',
            'capability_status' => 'Enabled', 'prepaid_enabled' => 10, 'consumed_units' => 7, 'synced_at' => now()] + $overrides);
        M365UserLicense::create(['client_id' => $c->id, 'tenant_id' => self::T1, 'user_object_id' => 'aaaaaaaa-0000-4000-8000-00000000000'.$c->id, 'display_name' => 'Uma User <b>x</b>',
            'user_principal_name' => 'uma@acme.example', 'account_enabled' => false, 'sku_ids' => [self::SKU_BP], 'synced_at' => now()]);
    }

    // ---- authorise flow ----------------------------------------------------------------------------------

    private function beginAuthorise(User $admin): array
    {
        $res = $this->actingAs($admin)->post(route('admin.partner.authorise'));
        $res->assertRedirect();
        $url = $res->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return ['url' => $url] + $q;
    }

    public function test_authorise_builds_pkce_url_for_the_partner_tenant_with_delegated_scopes(): void
    {
        $q = $this->beginAuthorise($this->admin());

        $this->assertStringStartsWith('https://login.microsoftonline.com/'.self::PARTNER.'/oauth2/v2.0/authorize?', $q['url']);
        $this->assertSame(self::APP, $q['client_id']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('S256', $q['code_challenge_method']);
        $this->assertSame('https://dash.example.test/admin/settings/microsoft-partner/callback', $q['redirect_uri']);
        foreach (['LicenseAssignment.Read.All', 'User.Read.All', 'offline_access', 'openid', 'profile'] as $scope) {
            $this->assertStringContainsString($scope, $q['scope']);
        }
        $this->assertStringNotContainsString('ReadWrite', $q['scope']);
        $this->assertGreaterThan(40, strlen($q['state']));
        $this->assertStringNotContainsString($this->appSecret, $q['url']);
    }

    public function test_callback_redeems_code_with_verifier_and_stores_the_refresh_token_encrypted(): void
    {
        $admin = $this->admin();
        $q = $this->beginAuthorise($admin);
        $idToken = $this->jwt(['tid' => self::PARTNER, 'aud' => self::APP, 'nonce' => $q['nonce'], 'name' => 'Pat Partner', 'preferred_username' => 'pat@partner.example']);
        Http::fake(['login.microsoftonline.com/'.self::PARTNER.'/oauth2/v2.0/token' => Http::response(['access_token' => 'x', 'refresh_token' => $this->refresh, 'id_token' => $idToken, 'expires_in' => 3600])]);

        $this->actingAs($admin)->get(route('admin.partner.callback', ['code' => 'the-code', 'state' => $q['state']]))
            ->assertRedirect(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']))
            ->assertSessionHas('success');

        Http::assertSent(function (HttpRequest $r) {
            $d = $r->data();

            return str_contains($r->url(), '/'.self::PARTNER.'/oauth2/v2.0/token')
                && $d['grant_type'] === 'authorization_code' && $d['code'] === 'the-code'
                && $d['client_id'] === self::APP && $d['client_secret'] === $this->appSecret
                && strlen($d['code_verifier']) >= 43 && $d['redirect_uri'] === 'https://dash.example.test/admin/settings/microsoft-partner/callback';
        });

        $status = LicensingAuth::status();
        $this->assertTrue($status['authorised']);
        $this->assertSame('Pat Partner', $status['name']);
        $raw = \DB::table('settings')->where('key', LicensingAuth::KEY)->value('value');
        $this->assertStringStartsWith('enc:v1:', $raw);
        $this->assertStringNotContainsString($this->refresh, $raw);
        $this->assertSame($this->refresh, LicensingAuth::state()['refresh_token']);

        $log = AuditLog::where('action', 'm365.authorise')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString($this->refresh, json_encode($log->toArray()));
    }

    public function test_state_is_single_use_and_a_wrong_state_or_foreign_tenant_is_refused(): void
    {
        $admin = $this->admin();
        $q = $this->beginAuthorise($admin);
        Http::fake(['login.microsoftonline.com/*' => Http::response([])]);

        $this->actingAs($admin)->get(route('admin.partner.callback', ['code' => 'c', 'state' => 'wrong']))->assertSessionHas('partner_error');
        // The right state still works once... but a wrong tenant in the ID token is refused.
        $idToken = $this->jwt(['tid' => self::T1, 'aud' => self::APP, 'nonce' => $q['nonce'], 'name' => 'Eve']);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['login.microsoftonline.com/*' => Http::response(['refresh_token' => $this->refresh, 'id_token' => $idToken])]);
        $this->actingAs($admin)->get(route('admin.partner.callback', ['code' => 'c', 'state' => $q['state']]))->assertSessionHas('partner_error');
        $this->assertFalse(LicensingAuth::isAuthorised());

        // Replay of the same state: the flow is gone.
        $this->actingAs($admin)->get(route('admin.partner.callback', ['code' => 'c', 'state' => $q['state']]))->assertSessionHas('partner_error');
        $this->assertFalse(LicensingAuth::isAuthorised());
    }

    public function test_disconnect_deletes_the_token_and_is_audited(): void
    {
        $this->authorised();
        $this->actingAs($this->admin())->post(route('admin.partner.disconnect'))->assertRedirect();

        $this->assertFalse(LicensingAuth::isAuthorised());
        $this->assertNotNull(AuditLog::where('action', 'm365.disconnect')->first());
    }

    public function test_licensing_settings_tab_shows_redirect_uri_copy_button_and_status(): void
    {
        $this->authorised();
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']))->assertOk()->getContent();

        $this->assertStringContainsString('https://dash.example.test/admin/settings/microsoft-partner/callback', $html);
        $this->assertStringContainsString('data-copy-for="m365-redirect"', $html);
        $this->assertStringContainsString('LicenseAssignment.Read.All', $html);
        $this->assertStringContainsString('Authorised as', $html);
        $this->assertStringContainsString('Pat Partner', $html);
        $this->assertStringContainsString('Re-authorise', $html);
        $this->assertStringNotContainsString($this->refresh, $html);
    }

    public function test_authorise_consent_and_disconnect_are_administrator_only(): void
    {
        $client = $this->client();
        foreach ([$this->tech(), $this->customer($client)] as $user) {
            $this->actingAs($user)->post(route('admin.partner.authorise'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.partner.disconnect'))->assertForbidden();
            $this->actingAs($user)->post(route('admin.partner.consent', $client))->assertForbidden();
            $this->actingAs($user)->get(route('admin.partner.callback'))->assertForbidden();
        }
    }

    // ---- per-tenant token ----------------------------------------------------------------------------------

    public function test_tenant_token_request_shape_and_refresh_token_rotation(): void
    {
        $this->authorised();
        $rotated = FakeCredential::secret('rotated');
        Http::fake($this->fakeTenant(self::T1, [], [], $rotated));

        $token = app(LicensingAuth::class)->accessTokenFor(strtoupper(self::T1));
        $this->assertSame('at-'.self::T1, $token);

        Http::assertSent(function (HttpRequest $r) {
            $d = $r->data();

            return $r->url() === 'https://login.microsoftonline.com/'.self::T1.'/oauth2/v2.0/token'
                && $d['grant_type'] === 'refresh_token' && $d['refresh_token'] === $this->refresh
                && $d['scope'] === 'https://graph.microsoft.com/.default offline_access'
                && $d['client_id'] === self::APP && $d['client_secret'] === $this->appSecret;
        });
        $this->assertSame($rotated, LicensingAuth::state()['refresh_token'], 'the rotated refresh token replaces the old one');

        // Cached (encrypted): a second call does not hit Microsoft again.
        app(LicensingAuth::class)->accessTokenFor(self::T1);
        Http::assertSentCount(1);
    }

    public function test_tenant_token_refuses_non_guid_tenant_and_missing_authorisation(): void
    {
        try {
            app(LicensingAuth::class)->accessTokenFor(self::T1);
            $this->fail('expected not_authorised');
        } catch (LicensingException $e) {
            $this->assertSame('not_authorised', $e->reason);
        }
        $this->authorised();
        $this->expectException(LicensingException::class);
        app(LicensingAuth::class)->accessTokenFor('../evil');
    }

    // ---- consent ------------------------------------------------------------------------------------------

    public function test_grant_consent_redirects_to_the_tenant_wide_admin_consent_url_and_callback_records_success(): void
    {
        $admin = $this->admin();
        $client = $this->client();

        $res = $this->actingAs($admin)->post(route('admin.partner.consent', $client))->assertRedirect();
        $url = $res->headers->get('Location');
        $this->assertStringStartsWith('https://login.microsoftonline.com/'.self::T1.'/adminconsent?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $this->assertSame(self::APP, $q['client_id']);
        $this->assertSame('https://dash.example.test/admin/settings/microsoft-partner/callback', $q['redirect_uri']);

        // wrong tenant in the answer
        $this->actingAs($admin)->get(route('admin.partner.callback', ['admin_consent' => 'True', 'tenant' => self::T2, 'state' => $q['state']]))->assertSessionHas('partner_error');
        $this->assertNull(M365TenantState::first());

        // state was consumed by the failed attempt: start again and succeed
        $q2 = $this->consentState($admin, $client);
        $this->actingAs($admin)->get(route('admin.partner.callback', ['admin_consent' => 'True', 'tenant' => self::T1, 'state' => $q2['state']]))->assertSessionHas('success');
        $this->assertSame('granted', M365TenantState::first()->consent_status);
        $this->assertNotNull(AuditLog::where('action', 'm365.consent')->first());

        // replay
        $this->actingAs($admin)->get(route('admin.partner.callback', ['admin_consent' => 'True', 'tenant' => self::T1, 'state' => $q2['state']]))->assertSessionHas('partner_error');
    }

    private function consentState(User $admin, Client $client): array
    {
        $url = $this->actingAs($admin)->post(route('admin.partner.consent', $client))->headers->get('Location');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q;
    }

    public function test_declined_consent_is_not_recorded_and_clients_without_a_guid_tenant_are_refused(): void
    {
        $admin = $this->admin();
        $client = $this->client();
        $q = $this->consentState($admin, $client);

        $this->actingAs($admin)->get(route('admin.partner.callback', ['error' => 'access_denied', 'state' => $q['state']]))->assertSessionHas('partner_error');
        $this->assertNull(M365TenantState::first());
        $this->assertNotNull(AuditLog::where('action', 'm365.consent.failed')->first());

        $bad = $this->client('Bad', 'not-a-guid');
        $this->actingAs($admin)->post(route('admin.partner.consent', $bad))->assertRedirect()->assertSessionHas('partner_error');
    }

    public function test_consent_error_during_sync_is_detected_recorded_and_does_not_stop_other_tenants(): void
    {
        $this->authorised();
        $a = $this->client('Alpha', self::T1);
        $b = $this->client('Beta', self::T2);

        Http::fake([
            'login.microsoftonline.com/'.self::T1.'/oauth2/v2.0/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS65001: The user or administrator has not consented to use the application. Trace ID: x'], 400),
            'login.microsoftonline.com/'.self::T2.'/oauth2/v2.0/token' => Http::response(['access_token' => 'at2', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/subscribedSkus*' => Http::response(['value' => [$this->sku(self::SKU_BP, 'SPB', 5, 3)]]),
            'graph.microsoft.com/v1.0/users*' => Http::response(['value' => []]),
        ]);

        $stats = app(M365Sync::class)->run();

        $this->assertSame(['total' => 2, 'ok' => 1, 'failed' => 1, 'skipped' => 0], $stats);
        $state = M365TenantState::where('client_id', $a->id)->first();
        $this->assertSame('missing', $state->consent_status);
        $this->assertSame('consent_required', $state->last_error_reason);
        $this->assertStringContainsString('AADSTS65001', $state->last_error);
        $this->assertSame('granted', M365TenantState::where('client_id', $b->id)->first()->consent_status);
        $this->assertSame(1, M365Subscription::where('client_id', $b->id)->count());
    }

    public function test_no_gdap_role_mfa_expired_and_throttled_errors_are_mapped(): void
    {
        $this->authorised();
        $c = $this->client();
        $cases = [
            ['AADSTS50020: User account does not exist in tenant', 400, 'no_gdap_role'],
            ['AADSTS50076: MFA required', 400, 'mfa_required'],
            ['AADSTS700082: The refresh token has expired', 400, 'reauthorise_required'],
        ];
        foreach ($cases as [$desc, $status, $reason]) {
            Cache::flush();
            Http::swap(new \Illuminate\Http\Client\Factory());
            Http::fake(['login.microsoftonline.com/*' => Http::response(['error' => 'invalid_grant', 'error_description' => $desc], $status)]);
            app(M365Sync::class)->syncClient($c);
            $this->assertSame($reason, M365TenantState::first()->last_error_reason, $desc);
        }

        // Graph 403 = no suitable role in the customer; 429 keeps Retry-After
        Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'a', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response(['error' => ['code' => 'Authorization_RequestDenied']], 403),
        ]);
        app(M365Sync::class)->syncClient($c);
        $this->assertSame('no_gdap_role', M365TenantState::first()->last_error_reason);

        Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'a', 'expires_in' => 3600]),
            'graph.microsoft.com/*' => Http::response('', 429, ['Retry-After' => '37']),
        ]);
        app(M365Sync::class)->syncClient($c);
        $state = M365TenantState::first();
        $this->assertSame('throttled', $state->last_error_reason);
        $this->assertSame(37, $state->retry_after);
    }

    // ---- sync storage --------------------------------------------------------------------------------------

    public function test_sync_stores_subscriptions_and_licensed_users_following_pagination(): void
    {
        $this->authorised();
        $c = $this->client();
        $u1 = 'aaaaaaaa-0000-4000-8000-000000000001';
        $u2 = 'aaaaaaaa-0000-4000-8000-000000000002';
        $u3 = 'aaaaaaaa-0000-4000-8000-000000000003';

        Http::fake([
            'login.microsoftonline.com/'.self::T1.'/oauth2/v2.0/token' => Http::response(['access_token' => 'at', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/subscribedSkus*' => Http::response(['value' => [
                $this->sku(self::SKU_BP, 'SPB', 10, 7, ['prepaidUnits' => ['enabled' => 10, 'suspended' => 1, 'warning' => 2]]),
                $this->sku(self::SKU_E3, 'SOME_NEW_SKU', 3, 3),
            ]]),
            'graph.microsoft.com/v1.0/users?$skiptoken=p2' => Http::response(['value' => [
                ['id' => $u3, 'displayName' => 'Cy', 'userPrincipalName' => 'cy@acme.example', 'accountEnabled' => true, 'assignedLicenses' => []],
            ]]),
            'graph.microsoft.com/v1.0/users*' => Http::response([
                'value' => [
                    ['id' => $u1, 'displayName' => 'Al', 'userPrincipalName' => 'al@acme.example', 'accountEnabled' => true, 'assignedLicenses' => [['skuId' => strtoupper(self::SKU_BP)], ['skuId' => self::SKU_E3]]],
                    ['id' => $u2, 'displayName' => 'Bo', 'userPrincipalName' => 'bo@acme.example', 'accountEnabled' => false, 'assignedLicenses' => [['skuId' => self::SKU_BP]]],
                ],
                '@odata.nextLink' => 'https://graph.microsoft.com/v1.0/users?$skiptoken=p2',
            ]),
        ]);

        $this->assertSame('ok', app(M365Sync::class)->syncClient($c));

        $bp = M365Subscription::where('sku_id', self::SKU_BP)->first();
        $this->assertSame('Microsoft 365 Business Premium', $bp->friendly_name);
        $this->assertSame([10, 1, 2, 7], [$bp->prepaid_enabled, $bp->prepaid_suspended, $bp->prepaid_warning, $bp->consumed_units]);
        $this->assertSame('warning', $bp->health());
        $this->assertNull(M365Subscription::where('sku_id', self::SKU_E3)->first()->friendly_name);
        $this->assertSame('SOME_NEW_SKU', M365Subscription::where('sku_id', self::SKU_E3)->first()->displayName());

        $this->assertSame(2, M365UserLicense::count(), 'unlicensed users are not stored');
        $al = M365UserLicense::where('user_object_id', $u1)->first();
        $this->assertEqualsCanonicalizing([self::SKU_BP, self::SKU_E3], $al->sku_ids);
        $this->assertFalse(M365UserLicense::where('user_object_id', $u2)->first()->account_enabled);

        Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/users?') && str_contains(urldecode($r->url()), '$select=id,displayName,userPrincipalName,accountEnabled,assignedLicenses') && $r->hasHeader('Authorization', 'Bearer at'));
        $this->assertSame('granted', M365TenantState::first()->consent_status);

        // A second sync replaces the snapshot (stale SKU and users disappear).
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake($this->fakeTenant(self::T1, [$this->sku(self::SKU_BP, 'SPB', 10, 1)], []));
        Cache::flush();
        app(M365Sync::class)->syncClient($c);
        $this->assertSame(1, M365Subscription::count());
        $this->assertSame(0, M365UserLicense::count());
    }

    public function test_next_link_to_another_host_stops_that_tenant_and_nothing_is_called(): void
    {
        $this->authorised();
        $c = $this->client();
        Http::fake([
            'login.microsoftonline.com/*' => Http::response(['access_token' => 'at', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/subscribedSkus*' => Http::response(['value' => [], '@odata.nextLink' => 'https://evil.example.com/steal']),
        ]);

        $this->assertSame('failed', app(M365Sync::class)->syncClient($c));
        $this->assertSame('unsafe_next_link', M365TenantState::first()->last_error_reason);
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'evil.example.com'));
    }

    public function test_sync_requires_authorisation_and_the_queue_job_records_a_partial_run(): void
    {
        $this->expectException(LicensingException::class);
        app(M365Sync::class)->run();
    }

    public function test_manual_sync_queues_a_run_and_is_audited_and_permission_gated(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->authorised();
        $c = $this->client();

        $this->actingAs($this->admin())->post(route('admin.m365.sync.client', $c))->assertRedirect(route('admin.m365.show', $c));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SyncM365LicensingJob::class);
        $this->assertNotNull(AuditLog::where('action', 'm365.sync.requested')->first());

        $this->actingAs($this->tech())->post(route('admin.m365.sync'))->assertForbidden(); // technician has no sync.run
    }

    public function test_the_job_runs_the_sync_and_marks_the_run_partial_when_one_tenant_fails(): void
    {
        $this->authorised();
        $this->client('Alpha', self::T1);
        $this->client('Beta', self::T2);
        Http::fake([
            'login.microsoftonline.com/'.self::T1.'/oauth2/v2.0/token' => Http::response(['error' => 'invalid_grant', 'error_description' => 'AADSTS65001'], 400),
            'login.microsoftonline.com/'.self::T2.'/oauth2/v2.0/token' => Http::response(['access_token' => 'a', 'expires_in' => 3600]),
            'graph.microsoft.com/v1.0/subscribedSkus*' => Http::response(['value' => [$this->sku(self::SKU_BP, 'SPB', 1, 1)]]),
            'graph.microsoft.com/v1.0/users*' => Http::response(['value' => []]),
        ]);

        $run = app(\App\Services\Sync\SyncDispatcher::class)->refreshM365Licences(null, null);
        $run->refresh();

        $this->assertSame(\App\Models\SyncRun::PARTIAL, $run->status);
        $this->assertSame(1, M365Subscription::count());
    }

    public function test_clearing_the_tenant_mapping_purges_the_snapshots(): void
    {
        $c = $this->client();
        $this->seedData($c);
        M365TenantState::create(['client_id' => $c->id, 'tenant_id' => self::T1, 'consent_status' => 'granted']);

        $original = $c->getAttributes();
        $c->forceFill(['microsoft_tenant_id' => null])->save();
        \App\Services\Microsoft\ClientTenantChange::revokeAndAudit($c, $original);

        $this->assertSame(0, M365Subscription::count() + M365UserLicense::count() + M365TenantState::count());
    }

    // ---- friendly names ------------------------------------------------------------------------------------

    public function test_friendly_names_come_from_the_bundled_list_with_fallback(): void
    {
        $this->assertSame('Microsoft 365 Business Premium', M365ProductNames::name('SPB'));
        $this->assertSame('Microsoft 365 Business Premium', M365ProductNames::name('spb'));
        $this->assertSame('Office 365 E3', M365ProductNames::nameOr('ENTERPRISEPACK'));
        $this->assertSame('TOTALLY_UNKNOWN', M365ProductNames::nameOr('TOTALLY_UNKNOWN'));
        $this->assertGreaterThan(300, count(M365ProductNames::map()));
    }

    public function test_product_name_refresh_parses_the_csv_from_the_fixed_host_and_refuses_other_hosts(): void
    {
        @unlink(M365ProductNames::refreshedPath());
        $rows = ["\xEF\xBB\xBFProduct_Display_Name,String_Id,GUID,Service_Plan_Name,Service_Plan_Id,Service_Plans_Included_Friendly_Names"];
        for ($i = 0; $i < 120; $i++) {
            $rows[] = "\"Product {$i}, Edition\",PART_{$i},guid,plan,planid,names";
        }
        $rows[] = '"Custom Test Product",CUSTOM_TEST,guid,plan,planid,names';
        Http::fake([
            'download.microsoft.com/*' => Http::response('', 302, ['Location' => 'https://learn.microsoft.com/csv-copy']),
            'learn.microsoft.com/csv-copy' => Http::response(implode("\n", $rows)),
        ]);

        try {
            $count = app(M365ProductNames::class)->refresh();
            $this->assertSame(121, $count);
            $this->assertSame('Custom Test Product', M365ProductNames::name('CUSTOM_TEST'));
            $this->assertSame('Product 5, Edition', M365ProductNames::name('PART_5'));
        } finally {
            @unlink(M365ProductNames::refreshedPath());
            M365ProductNames::forget();
        }

        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['download.microsoft.com/*' => Http::response('', 302, ['Location' => 'https://evil.example.com/x.csv'])]);
        try {
            app(M365ProductNames::class)->refresh();
            $this->fail('expected refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not a Microsoft download host', $e->getMessage());
        }
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'evil.example.com'));
        $this->assertFalse(M365ProductNames::allowedUrl('http://download.microsoft.com/x'));
        $this->assertFalse(M365ProductNames::allowedUrl('https://download.microsoft.com.evil.com/x'));
    }

    public function test_refresh_command_fails_cleanly_on_a_bad_download(): void
    {
        Http::fake(['download.microsoft.com/*' => Http::response('not,a,product,list', 200)]);
        $this->artisan('m365:refresh-product-names')->assertFailed();
        $this->assertFileDoesNotExist(M365ProductNames::refreshedPath());
    }

    // ---- staff UI -----------------------------------------------------------------------------------------

    public function test_staff_list_and_detail_show_totals_warnings_and_users(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->seedData($a);
        $b = $this->client('Beta', self::T2);
        M365TenantState::create(['client_id' => $b->id, 'tenant_id' => self::T2, 'consent_status' => 'missing', 'last_error_reason' => 'consent_required', 'last_error' => 'needs consent']);
        $this->client('NoTenant', null);

        $list = $this->actingAs($this->tech())->get(route('admin.m365.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Alpha', $list);
        $this->assertStringContainsString('Beta', $list);
        $this->assertStringNotContainsString('NoTenant', $list);
        $this->assertStringContainsString('3 unassigned', $list);
        $this->assertStringContainsString('1 disabled users licensed', $list);
        $this->assertStringContainsString('Consent missing', $list);

        $detail = $this->actingAs($this->admin())->get(route('admin.m365.show', $a))->assertOk()->getContent();
        $this->assertStringContainsString('Microsoft 365 Business Premium', $detail);
        $this->assertStringContainsString('uma@acme.example', $detail);
        $this->assertStringContainsString('Uma User &lt;b&gt;x&lt;/b&gt;', $detail, 'user text is escaped');
        $this->assertStringNotContainsString('<b>x</b>', $detail);

        $this->actingAs($this->admin())->get(route('admin.m365.index', ['filter' => 'warnings']))->assertOk();
        $this->actingAs($this->admin())->get(route('admin.m365.show', $a).'?q=uma&filter=disabled')->assertOk()->assertSee('uma@acme.example');
        $this->actingAs($this->admin())->get(route('admin.m365.show', $a).'?q=nobody')->assertOk()->assertDontSee('uma@acme.example');
        $this->actingAs($this->admin())->get(route('admin.m365.show', $this->client('NoTenant2', null)))->assertNotFound();
    }

    public function test_pool_skus_are_left_out_of_totals(): void
    {
        $c = $this->client();
        $this->seedData($c);
        M365Subscription::create(['client_id' => $c->id, 'tenant_id' => self::T1, 'sku_id' => self::SKU_E3, 'sku_part_number' => 'FLOW_FREE', 'prepaid_enabled' => 10000, 'consumed_units' => 2, 'capability_status' => 'Enabled']);

        $summary = \App\Services\Microsoft\Licensing\M365Overview::client($c, false)['summary'];
        $this->assertSame(10, $summary['total']);
        $this->assertSame(3, $summary['available']);
    }

    // ---- customer isolation ---------------------------------------------------------------------------------

    public function test_customer_sees_only_their_own_clients_tenant_without_billing_internals(): void
    {
        $a = $this->client('Alpha Co', self::T1);
        $b = $this->client('Beta Co', self::T2);
        $this->seedData($a);
        M365Subscription::create(['client_id' => $b->id, 'tenant_id' => self::T2, 'sku_id' => self::SKU_E3, 'sku_part_number' => 'ENTERPRISEPACK', 'friendly_name' => 'Office 365 E3 SECRET-B', 'prepaid_enabled' => 4, 'consumed_units' => 4]);
        M365UserLicense::create(['client_id' => $b->id, 'tenant_id' => self::T2, 'user_object_id' => 'bbbbbbbb-0000-4000-8000-000000000001', 'display_name' => 'Bea Beta', 'user_principal_name' => 'bea@beta.example', 'account_enabled' => true, 'sku_ids' => [self::SKU_E3]]);
        M365BillingLink::create(['client_id' => $a->id, 'sku_id' => self::SKU_BP, 'halo_recurring_invoice_id' => 700, 'halo_recurring_invoice_name' => 'HALO-INTERNAL-INV', 'halo_line_id' => 801, 'halo_line_label' => 'HALO-LINE', 'billed_quantity' => 99]);

        $html = $this->actingAs($this->customer($a))->get(route('m365.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Microsoft 365 Business Premium', $html);
        $this->assertStringContainsString('uma@acme.example', $html);
        foreach (['SECRET-B', 'Bea Beta', 'bea@beta.example', 'HALO-INTERNAL-INV', 'HALO-LINE', 'Billed in HaloPSA', self::T1, self::T2, 'Beta Co'] as $leak) {
            $this->assertStringNotContainsString($leak, $html, $leak);
        }

        // Asking for the other client explicitly falls back to their own (never B's data).
        $other = $this->actingAs($this->customer($a))->get(route('m365.index', ['client' => $b->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('SECRET-B', $other);
        $this->assertStringNotContainsString('Bea Beta', $other);
    }

    public function test_customer_needs_the_permission_a_tenant_and_cannot_use_staff_routes(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->actingAs($this->customer($a, false))->get(route('m365.index'))->assertForbidden();

        $noTenant = $this->client('Plain', null);
        $this->actingAs($this->customer($noTenant))->get(route('m365.index'))->assertForbidden();

        $user = $this->customer($a);
        $this->actingAs($user)->get(route('admin.m365.index'))->assertForbidden();
        $this->actingAs($user)->get(route('admin.m365.show', $a))->assertForbidden();
        $this->actingAs($user)->get(route('admin.m365.halo.lines', $a))->assertForbidden();
        $this->actingAs($user)->post(route('admin.m365.billing.push', [$a, self::SKU_BP]))->assertForbidden();
        $this->actingAs($user)->post(route('admin.m365.sync'))->assertForbidden();
    }

    public function test_policy_isolates_by_assigned_client(): void
    {
        $a = $this->client('Alpha', self::T1);
        $b = $this->client('Beta', self::T2);
        $this->seedData($a);
        $user = $this->customer($a);

        $sub = M365Subscription::where('client_id', $a->id)->first();
        $this->assertTrue($user->can('view', $sub));
        $this->assertTrue($user->can('viewClient', [M365Subscription::class, $a]));
        $this->assertFalse($user->can('viewClient', [M365Subscription::class, $b]));
        $this->assertTrue($this->tech()->can('viewClient', [M365Subscription::class, $b]));
    }

    private function navCustomerSees(Client $c): bool
    {
        $html = $this->actingAs($this->customer($c))->get(route('dashboard'))->assertOk()->getContent();

        return str_contains($html, 'href="'.route('m365.index').'"');
    }

    public function test_navigation_item_depends_on_permission_and_tenant(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->seedData($a);
        $this->assertTrue($this->navCustomerSees($a));
        $plain = $this->client('Plain', null);
        $this->assertFalse($this->navCustomerSees($plain));
        $noPerm = $this->customer($a, false);
        $this->actingAs($noPerm)->get(route('dashboard'))->assertOk()->assertDontSee(route('m365.index'), false);
    }

    public function test_nav_hidden_when_tenant_mapped_but_nothing_synced(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->assertFalse($this->navCustomerSees($a));
        $this->actingAs($this->customer($a))->get(route('m365.index'))->assertRedirect(route('dashboard'));
    }

    public function test_nav_hidden_when_only_pool_skus_are_synced(): void
    {
        $a = $this->client('Alpha', self::T1);
        M365Subscription::create(['client_id' => $a->id, 'tenant_id' => self::T1, 'sku_id' => self::SKU_E3, 'sku_part_number' => 'FLOW_FREE',
            'capability_status' => 'Enabled', 'prepaid_enabled' => 10000, 'consumed_units' => 3, 'synced_at' => now()]);
        $this->assertFalse($this->navCustomerSees($a));
        $this->actingAs($this->customer($a))->get(route('m365.index'))->assertRedirect(route('dashboard'));
    }

    public function test_nav_and_dashboard_tile_shown_for_a_real_subscription(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->seedData($a);
        $user = $this->customer($a);
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertSee('Microsoft 365')->assertSee('href="'.route('m365.index').'"', false);
        $this->actingAs($user)->get(route('m365.index'))->assertOk();
    }

    public function test_another_clients_subscriptions_do_not_count(): void
    {
        $mine = $this->client('Mine', self::T1);
        $other = $this->client('Other', self::T2);
        M365Subscription::create(['client_id' => $other->id, 'tenant_id' => self::T2, 'sku_id' => self::SKU_BP, 'sku_part_number' => 'SPB',
            'capability_status' => 'Enabled', 'prepaid_enabled' => 10, 'consumed_units' => 2, 'synced_at' => now()]);
        $this->assertFalse($this->navCustomerSees($mine));
        $this->actingAs($this->customer($mine))->get(route('m365.index'))->assertRedirect(route('dashboard'));
    }

    public function test_staff_are_unaffected_by_the_customer_rule(): void
    {
        $a = $this->client('Alpha', self::T1);
        $this->actingAs($this->admin())->get(route('admin.m365.index'))->assertOk();
        $this->actingAs($this->customer($a))->get(route('admin.m365.index'))->assertForbidden();
    }

    // ---- permissions and migration -------------------------------------------------------------------------

    public function test_permissions_billing_is_staff_only_view_is_customer_grantable(): void
    {
        $this->assertContains('m365.billing', StaffPermissions::STAFF_ONLY);
        $this->assertNotContains('m365.view', StaffPermissions::STAFF_ONLY);

        $role = \Spatie\Permission\Models\Role::findByName('Customer');
        $this->assertTrue($role->hasPermissionTo('m365.view'));
        $this->assertFalse($role->hasPermissionTo('m365.billing'));
        $this->assertTrue(\Spatie\Permission\Models\Role::findByName('Administrator')->hasPermissionTo('m365.billing'));
        $this->assertFalse(\Spatie\Permission\Models\Role::findByName('Technician')->hasPermissionTo('m365.billing'));

        $this->actingAs($this->admin())->post(route('admin.permissions.update'), ['permissions' => ['Customer' => ['m365.billing' => '1', 'm365.view' => '1']]])->assertSessionHasErrors('permissions');
        $this->assertFalse($role->fresh()->hasPermissionTo('m365.billing'), 'billing can never be granted to a customer role');
    }

    public function test_migrations_are_idempotent(): void
    {
        $role = \Spatie\Permission\Models\Role::findByName('Customer');
        $role->revokePermissionTo('m365.view');
        $migration = require database_path('migrations/2026_12_09_000002_add_m365_permissions.php');
        $migration->up();
        $migration->up();
        $this->assertTrue($role->fresh()->hasPermissionTo('m365.view'));
        $this->assertSame(1, \Spatie\Permission\Models\Permission::where('name', 'm365.view')->count());

        $tables = require database_path('migrations/2026_12_09_000001_create_m365_tables.php');
        $tables->up();
        $tables->up();
        foreach (['m365_subscriptions', 'm365_user_licenses', 'm365_tenant_states', 'm365_billing_links'] as $t) {
            $this->assertTrue(Schema::hasTable($t));
        }
    }

    // ---- HaloPSA billing --------------------------------------------------------------------------------------

    private function fakeHalo(array $lines = null, ?int $invoiceClientId = 42): void
    {
        $lines ??= [['id' => 801, 'item_shortdescription' => 'M365 Business Premium', 'qty_order' => 8, 'unit_price' => 30, 'isinactive' => false], ['id' => 802, 'item_shortdescription' => 'Other', 'qty_order' => 1]];
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'client_id' => 'cid', 'api_key' => FakeCredential::secret('halo')]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'halo.example.com/auth/token*' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            'halo.example.com/api/recurringinvoice/updatelines*' => Http::response([['id' => 801]]),
            'halo.example.com/api/recurringinvoice/700*' => Http::response(['id' => 700, 'lines' => $lines]),
            'halo.example.com/api/recurringinvoice*' => Http::response(['record_count' => 1, 'invoices' => [['id' => 700, 'name' => 'Managed services', 'client_id' => $invoiceClientId, 'contract_ref' => 'MS-1', 'lines' => $lines]]]),
        ]);
        Cache::flush();
    }

    public function test_compare_calculates_match_mismatch_unlinked_and_assigned_over_billed(): void
    {
        $c = $this->client();
        $sub = M365Subscription::create(['client_id' => $c->id, 'tenant_id' => self::T1, 'sku_id' => self::SKU_BP, 'sku_part_number' => 'SPB', 'prepaid_enabled' => 10, 'consumed_units' => 9]);
        $link = fn (?int $billed) => new M365BillingLink(['client_id' => $c->id, 'sku_id' => self::SKU_BP, 'billed_quantity' => $billed]);

        $this->assertSame('unlinked', M365Billing::compare($sub, null)['status']);
        $this->assertSame('unknown', M365Billing::compare($sub, $link(null))['status']);
        $this->assertSame('match', M365Billing::compare($sub, $link(10))['status']);
        $m = M365Billing::compare($sub, $link(8));
        $this->assertSame('mismatch', $m['status']);
        $this->assertSame(2, $m['delta']);
        $this->assertTrue($m['assigned_over_billed']);
        $this->assertFalse(M365Billing::compare($sub, $link(10))['assigned_over_billed']);
    }

    public function test_billing_link_picker_uses_the_clients_own_halo_invoices_and_rejects_foreign_ids(): void
    {
        $this->fakeHalo();
        $c = $this->client();
        $this->seedData($c);
        $admin = $this->admin();

        $json = $this->actingAs($admin)->getJson(route('admin.m365.halo.lines', $c))->assertOk()->json();
        $this->assertSame(700, $json['invoices'][0]['id']);
        $this->assertSame('M365 Business Premium', $json['invoices'][0]['lines'][0]['label']);
        $this->assertSame(8, $json['invoices'][0]['lines'][0]['quantity']);

        $this->actingAs($admin)->putJson(route('admin.m365.billing.link', [$c, self::SKU_BP]), ['recurring_invoice_id' => 999, 'line_id' => 801])->assertStatus(422);
        $this->actingAs($admin)->putJson(route('admin.m365.billing.link', [$c, self::SKU_BP]), ['recurring_invoice_id' => 700, 'line_id' => 999])->assertStatus(422);
        $this->actingAs($admin)->putJson(route('admin.m365.billing.link', [$c, self::SKU_E3]), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertStatus(422); // not this client's package
        $this->assertSame(0, M365BillingLink::count());

        $this->actingAs($admin)->putJson(route('admin.m365.billing.link', [$c, self::SKU_BP]), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertOk()->assertJson(['linked' => true, 'billed_quantity' => 8]);
        $link = M365BillingLink::first();
        $this->assertSame(8, $link->billed_quantity);
        $this->assertNotNull(AuditLog::where('action', 'm365.billing.linked')->first());

        $this->actingAs($admin)->get(route('admin.m365.show', $c))->assertOk()->assertSee('Billed 8 vs purchased 10', false);
        $list = $this->actingAs($admin)->get(route('admin.m365.index'))->assertOk()->getContent();
        $this->assertStringContainsString('1 billing mismatch', $list);
        $this->assertStringContainsString('1 licence package', $list);
    }

    public function test_technician_without_billing_permission_cannot_use_billing_and_sees_no_billing_column(): void
    {
        $this->fakeHalo();
        $c = $this->client();
        $this->seedData($c);
        $tech = $this->tech();

        $this->actingAs($tech)->getJson(route('admin.m365.halo.lines', $c))->assertForbidden();
        $this->actingAs($tech)->putJson(route('admin.m365.billing.link', [$c, self::SKU_BP]), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertForbidden();
        $this->actingAs($tech)->post(route('admin.m365.billing.push', [$c, self::SKU_BP]), ['confirm' => 1])->assertForbidden();
        $this->actingAs($tech)->get(route('admin.m365.show', $c))->assertOk()->assertDontSee('Billed in HaloPSA');
    }

    public function test_refresh_reads_billed_quantities_and_flags_missing_lines(): void
    {
        $this->fakeHalo();
        $c = $this->client();
        $this->seedData($c);
        M365BillingLink::create(['client_id' => $c->id, 'sku_id' => self::SKU_BP, 'halo_recurring_invoice_id' => 700, 'halo_recurring_invoice_name' => 'x', 'halo_line_id' => 801, 'billed_quantity' => 1]);

        $this->assertSame(1, app(M365Billing::class)->refreshClient($c));
        $this->assertSame(8, M365BillingLink::first()->billed_quantity);

        M365BillingLink::first()->update(['halo_line_id' => 555]);
        $this->assertSame(0, app(M365Billing::class)->refreshClient($c));
        $this->assertNull(M365BillingLink::first()->billed_quantity);
        $this->assertStringContainsString('not found', M365BillingLink::first()->billing_error);
    }

    public function test_push_requires_confirmation_updates_only_the_quantity_and_is_audited(): void
    {
        $this->fakeHalo();
        $c = $this->client();
        $this->seedData($c);
        M365BillingLink::create(['client_id' => $c->id, 'sku_id' => self::SKU_BP, 'halo_recurring_invoice_id' => 700, 'halo_recurring_invoice_name' => 'x', 'halo_line_id' => 801, 'billed_quantity' => 8]);
        $admin = $this->admin();
        $url = route('admin.m365.billing.push', [$c, self::SKU_BP]);

        $this->actingAs($admin)->post($url)->assertSessionHasErrors('confirm');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'updatelines'));

        $this->actingAs($admin)->post($url, ['confirm' => 1])->assertRedirect(route('admin.m365.show', $c))->assertSessionHas('status');

        Http::assertSent(function (HttpRequest $r) {
            if (! str_contains($r->url(), 'recurringinvoice/updatelines')) {
                return false;
            }
            $line = $r->data()[0];

            return $line['id'] === 801 && $line['recurring_invoice_id'] === 700 && $line['qty_order'] === 10
                && $line['unit_price'] === 30 && $line['item_shortdescription'] === 'M365 Business Premium';
        });
        $link = M365BillingLink::first();
        $this->assertSame(10, $link->billed_quantity);
        $this->assertNotNull($link->last_pushed_at);
        $log = AuditLog::where('action', 'm365.billing.pushed')->first();
        $this->assertSame(8, $log->old_values['billed_quantity']);
        $this->assertSame(10, $log->new_values['quantity']);
    }

    public function test_disconnect_during_a_token_redemption_is_not_undone_by_the_rotated_token(): void
    {
        $this->authorised();
        $rotated = FakeCredential::secret('rotated');
        Http::fake([
            'login.microsoftonline.com/'.self::T1.'/oauth2/v2.0/token' => function () use ($rotated) {
                // An administrator disconnects while Microsoft is answering.
                Setting::put(LicensingAuth::KEY, ['refresh_token' => '', 'authorised_name' => '', 'authorised_upn' => '', 'authorised_at' => null, 'rotated_at' => null]);

                return Http::response(['access_token' => 'at', 'expires_in' => 3600, 'refresh_token' => $rotated]);
            },
        ]);

        try {
            app(LicensingAuth::class)->accessTokenFor(self::T1);
            $this->fail('Expected the redemption to be discarded.');
        } catch (LicensingException $e) {
            $this->assertSame('reauthorise_required', $e->reason);
        }

        $this->assertSame('', LicensingAuth::state()['refresh_token']);
        $this->assertFalse(LicensingAuth::status()['authorised']);
    }

    public function test_invoices_halo_reports_for_another_client_are_never_offered_linked_or_pushed(): void
    {
        // Halo ignoring the client_id filter must not expose another client's recurring invoice.
        $this->fakeHalo(null, 999);
        $c = $this->client();
        $this->seedData($c);
        $admin = $this->admin();

        $json = $this->actingAs($admin)->getJson(route('admin.m365.halo.lines', $c))->assertOk()->json();
        $this->assertSame([], $json['invoices']);
        $this->actingAs($admin)->putJson(route('admin.m365.billing.link', [$c, self::SKU_BP]), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertStatus(422);

        // A link made earlier, whose invoice Halo now reports under another client, cannot be pushed.
        M365BillingLink::create(['client_id' => $c->id, 'sku_id' => self::SKU_BP, 'halo_recurring_invoice_id' => 700, 'halo_recurring_invoice_name' => 'x', 'halo_line_id' => 801, 'billed_quantity' => 8]);
        $this->actingAs($admin)->post(route('admin.m365.billing.push', [$c, self::SKU_BP]), ['confirm' => 1])->assertSessionHas('error', 'The linked recurring invoice no longer belongs to this client in HaloPSA.');
        Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'updatelines'));

        // Missing client_id on the Halo row counts as not matching.
        $this->fakeHalo(null, null);
        $this->assertSame([], app(M365Billing::class)->pickerFor($c));
    }

    public function test_push_without_a_link_or_without_halo_changes_nothing(): void
    {
        $c = $this->client();
        $this->seedData($c);
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.m365.billing.push', [$c, self::SKU_BP]), ['confirm' => 1])->assertNotFound();

        M365BillingLink::create(['client_id' => $c->id, 'sku_id' => self::SKU_BP, 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 8]);
        $this->actingAs($admin)->post(route('admin.m365.billing.push', [$c, self::SKU_BP]), ['confirm' => 1])->assertRedirect()->assertSessionHas('error');
        $this->assertSame(8, M365BillingLink::first()->billed_quantity);
        $this->actingAs($admin)->post(route('admin.m365.billing.push', [$c, 'not-a-guid']), ['confirm' => 1])->assertNotFound();
    }

    public function test_help_articles_exist_and_are_tagged(): void
    {
        $repo = \App\Support\Help\HelpRepository::make();
        $client = collect($repo->visibleTo($this->admin()))->firstWhere('slug', 'viewing-microsoft-365-licences');
        $this->assertNotNull($client);
        $this->assertSame('m365.view', $client->permission);
        $this->assertNotNull(collect($repo->visibleTo($this->admin()))->firstWhere('slug', 'microsoft-365-licensing'));

        $c = $this->client();
        $this->assertNotNull(collect($repo->visibleTo($this->customer($c)))->firstWhere('slug', 'viewing-microsoft-365-licences'));
        $this->assertNull(collect($repo->visibleTo($this->customer($c)))->firstWhere('slug', 'microsoft-365-licensing'));
        $this->assertNull(collect($repo->visibleTo($this->customer($this->client('Z', null), false)))->firstWhere('slug', 'viewing-microsoft-365-licences'));
    }
}
