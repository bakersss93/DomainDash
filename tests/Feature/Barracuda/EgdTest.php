<?php

namespace Tests\Feature\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaEgdAccount;
use App\Models\Setting;
use App\Services\Barracuda\BarracudaEmailStats;
use App\Services\Barracuda\BarracudaException;
use App\Services\Barracuda\BarracudaSettings;
use App\Services\Barracuda\BarracudaSync;
use App\Services\Barracuda\EgdClient;
use App\Services\Barracuda\EgdStatistics;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeCredential;

class EgdTest extends BarracudaTestCase
{
    private string $egdSecret;

    protected function setUp(): void
    {
        parent::setUp();
        $this->egdSecret = FakeCredential::secret('egd');
    }

    private function egd(array $over = []): void
    {
        $s = BarracudaSettings::all();
        Setting::put(BarracudaSettings::KEY, array_replace($s, ['egd' => $over + ['enabled' => true, 'region' => 'us', 'client_id' => 'egd-id', 'client_secret' => $this->egdSecret]]));
    }

    private function fakeEgd(string $api = 'api.barracudanetworks.com', string $login = 'login.bts.barracudanetworks.com'): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            $login.'/token' => Http::response(['access_token' => 'egd-tok', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'ess:account:read']),
            $api.'/beta/accounts/ess*' => Http::response(['resultsCount' => 1, 'pageNum' => 0, 'itemsTotal' => 1, 'pagesTotal' => 1, 'results' => [['accountName' => 'Acme Pty Ltd', 'accountId' => '1001', 'region' => 'US', 'status' => 'ACTIVE']]]),
            $api.'/beta/accounts/1001/ess/domains*' => Http::response(['resultsCount' => 1, 'pageNum' => 0, 'itemsTotal' => 1, 'pagesTotal' => 1, 'results' => [['domainId' => 4, 'domainName' => 'Acme.example', 'status' => 'VERIFIED', 'type' => 'ESS']]]),
            $api.'/beta/accounts/1001/ess/statistics*' => Http::response(['accountId' => '1001', 'type' => 'email', 'period' => '24h', 'count' => '2',
                'inbound' => [
                    'allowed:none:_total' => ['2026-12-10T00:00:00Z' => 90, '2026-12-11T00:00:00Z' => 80],
                    'allowed:none:something' => ['2026-12-10T00:00:00Z' => 999],
                    'blocked:spam:_total' => ['2026-12-10T00:00:00Z' => 7],
                    'quarantined:phishing:_total' => ['2026-12-11T00:00:00Z' => 3],
                ],
                'outbound' => ['allowed:none:_total' => ['2026-12-10T00:00:00Z' => 11]]]),
        ]);
    }

    public function test_us_and_uk_regions_select_the_documented_urls(): void
    {
        $this->egd(['region' => 'us']);
        $this->assertSame('https://api.barracudanetworks.com', BarracudaSettings::egdApiBase());
        $this->assertSame('https://login.bts.barracudanetworks.com/token', BarracudaSettings::egdAuthUrl());

        $this->egd(['region' => 'uk']);
        $this->assertSame('https://uk.api.barracudanetworks.com', BarracudaSettings::egdApiBase());
        $this->assertSame('https://uk.login.bts.barracudanetworks.com/token', BarracudaSettings::egdAuthUrl());
        $this->assertTrue(BarracudaSettings::egdConfigured());
    }

    public function test_other_region_uses_admin_urls_but_only_barracuda_hosts(): void
    {
        $this->egd(['region' => 'other', 'api_base_url' => 'https://au.api.barracudanetworks.com/', 'egd_auth_url' => 'https://au.login.bts.barracudanetworks.com/token']);
        $this->assertSame('https://au.api.barracudanetworks.com', BarracudaSettings::egdApiBase());
        $this->assertTrue(BarracudaSettings::egdConfigured());

        foreach (['https://api.evil.example.com', 'http://au.api.barracudanetworks.com', 'https://barracudanetworks.com.evil.example', 'https://au.api.barracudanetworks.com/beta'] as $bad) {
            $this->egd(['region' => 'other', 'api_base_url' => $bad, 'egd_auth_url' => 'https://au.login.bts.barracudanetworks.com/token']);
            $this->assertNull(BarracudaSettings::egdApiBase(), $bad);
            $this->assertFalse(BarracudaSettings::egdConfigured());
        }

        $this->egd(['region' => 'other', 'api_base_url' => 'https://au.api.barracudanetworks.com', 'egd_auth_url' => 'https://evil.example.com/token']);
        $this->assertNull(BarracudaSettings::egdAuthUrl());
    }

    public function test_settings_form_rejects_a_non_barracuda_host_for_other(): void
    {
        $admin = $this->admin();
        $payload = ['enabled' => 1, 'region' => 'other', 'api_base_url' => 'https://api.evil.example.com', 'egd_auth_url' => 'https://login.bts.barracudanetworks.com/token', 'client_id' => 'x', 'client_secret' => 'y'];

        $this->actingAs($admin)->post(route('admin.barracuda.settings.egd'), $payload)->assertSessionHasErrors('api_base_url');
        $this->actingAs($admin)->post(route('admin.barracuda.settings.egd'), ['api_base_url' => 'https://au.api.barracudanetworks.com', 'egd_auth_url' => 'https://evil.example.com/token'] + $payload)->assertSessionHasErrors('egd_auth_url');
        $this->assertFalse(BarracudaSettings::egd()['enabled']);

        $this->actingAs($admin)->post(route('admin.barracuda.settings.egd'), ['api_base_url' => 'https://au.api.barracudanetworks.com', 'egd_auth_url' => 'https://au.login.bts.barracudanetworks.com/token'] + $payload)->assertSessionHasNoErrors();
        $this->assertSame('other', BarracudaSettings::egdRegion());
    }

    public function test_token_uses_basic_auth_scope_and_is_cached(): void
    {
        $this->egd();
        $this->fakeEgd();
        $client = app(EgdClient::class);
        $client->accounts();
        $client->domains('1001');

        Http::assertSent(function (Request $r) {
            if ($r->url() !== 'https://login.bts.barracudanetworks.com/token') {
                return false;
            }

            return $r->method() === 'POST' && $r->header('Authorization')[0] === 'Basic '.base64_encode('egd-id:'.$this->egdSecret)
                && $r->data() === ['grant_type' => 'client_credentials', 'scope' => 'ess:account:read'] && $r->hasHeader('User-Agent');
        });
        $tokenCalls = collect(Http::recorded())->filter(fn ($p) => str_ends_with($p[0]->url(), '/token'))->count();
        $this->assertSame(1, $tokenCalls);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/beta/accounts/ess') && $r->header('Authorization')[0] === 'Bearer egd-tok');
    }

    public function test_statistics_reduce_counts_only_total_reasons(): void
    {
        $this->egd();
        $this->fakeEgd();
        $reduced = EgdStatistics::reduce(app(EgdClient::class)->statistics('1001'));

        $this->assertSame(180, $reduced['inbound']['total']);
        $this->assertSame(['allowed' => 170, 'blocked' => 7, 'quarantined' => 3, 'deferred' => 0], $reduced['inbound']['actions']);
        $this->assertSame(['spam' => 7, 'phishing' => 3], $reduced['inbound']['threats']);
        $this->assertSame(11, $reduced['outbound']['total']);
        $this->assertSame(['2026-12-10', '2026-12-11'], array_keys($reduced['inbound']['daily']));
    }

    public function test_sync_stores_domains_and_statistics_for_accounts_with_the_same_id_and_never_fails_the_run(): void
    {
        $this->egd();
        $this->account($this->clientA, '1001', 'Acme Pty Ltd');
        $this->fakeEgd();

        $this->assertNull(app(BarracudaSync::class)->syncEgd());

        $egd = BarracudaEgdAccount::where('account_id', '1001')->first();
        $this->assertNull($egd->client_id);
        $this->assertSame('acme.example', $egd->domains[0]['name']);
        $this->assertSame(180, $egd->statistics['inbound']['total']);
        // No fallback by matching IDs (the two APIs may use different ID spaces): only an explicit mapping counts.
        $this->assertNull(BarracudaEmailStats::egdAccountFor($this->clientA));
        $egd->update(['client_id' => $this->clientA->id]);
        $this->assertSame($egd->id, BarracudaEmailStats::egdAccountFor($this->clientA)?->id);
        $this->assertNull(BarracudaEmailStats::egdAccountFor($this->clientB));
    }

    public function test_daily_history_is_archived_and_extends_the_api_window_beyond_30_days(): void
    {
        $this->egd();
        $acc = \App\Models\BarracudaEgdAccount::create(['account_id' => 'h1', 'name' => 'H', 'listed' => true]);
        $old = date('Y-m-d', strtotime('-50 days'));
        $recent = date('Y-m-d', strtotime('-1 day'));
        // An earlier sync stored a day that has since dropped out of the API's 30-day window.
        \App\Models\BarracudaEgdDaily::create(['barracuda_egd_account_id' => $acc->id, 'day' => $old, 'direction' => 'inbound', 'actions' => ['allowed' => 5, 'blocked' => 2], 'threats' => ['spam' => 2]]);

        $stats = ['period' => '24h', 'count' => 30,
            'inbound' => ['total' => 10, 'actions' => ['allowed' => 8, 'blocked' => 2], 'threats' => ['spam' => 2], 'daily' => [$recent => ['allowed' => 8, 'blocked' => 2]], 'threat_daily' => [$recent => ['spam' => 2]]],
            'outbound' => ['total' => 4, 'actions' => ['allowed' => 4], 'threats' => [], 'daily' => [$recent => ['allowed' => 4]], 'threat_daily' => []]];
        \App\Services\Barracuda\EgdHistory::record($acc, $stats);
        \App\Services\Barracuda\EgdHistory::record($acc, $stats);   // idempotent: same day is updated, not duplicated

        $this->assertSame(3, \App\Models\BarracudaEgdDaily::count());
        $merged = \App\Services\Barracuda\EgdHistory::extend($acc, $stats);
        $this->assertSame([$old, $recent], array_keys($merged['inbound']['daily']));
        $this->assertSame(17, $merged['inbound']['total']);
        $this->assertSame(4, $merged['outbound']['total']);
        $this->assertSame(['spam' => 4], $merged['inbound']['threats']);
        $this->assertSame(30, $merged['count']);
        // Only the days we have are offered: 60/90 appear once history reaches them.
        $this->assertSame(30, \App\Services\Barracuda\EmailChart::range(null, 30));
        $this->assertSame(60, \App\Services\Barracuda\EmailChart::range('60', 75));
        $this->assertSame(30, \App\Services\Barracuda\EmailChart::range('90', 45));
    }

    public function test_an_api_failure_is_reported_but_does_not_throw(): void
    {
        $this->egd();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['login.bts.barracudanetworks.com/token' => Http::response(['error' => 'invalid_client'], 401)]);

        $msg = app(BarracudaSync::class)->syncEgd();

        $this->assertStringContainsString('refused to issue a token', (string) $msg);
        $this->assertStringNotContainsString($this->egdSecret, (string) $msg);
        $this->assertNotEmpty(Setting::get(BarracudaSync::STATE_KEY)['egd_error']);
    }

    public function test_statistics_prefer_egd_when_healthy_otherwise_fall_back_to_the_value_report_then_nothing(): void
    {
        $this->egd();
        $a = $this->account($this->clientA, '1001', 'Acme Pty Ltd');
        $a->reports()->update(['widgets' => [['name' => 'Inbound email scanned', 'data' => [['count' => 55]]], ['name' => 'Unrelated', 'data' => [1]]]]);
        BarracudaEgdAccount::create(['account_id' => '1001', 'client_id' => $this->clientA->id, 'name' => 'Acme', 'statistics' => ['period' => '24h', 'count' => 30, 'inbound' => ['total' => 5, 'actions' => [], 'threats' => [], 'daily' => []], 'outbound' => ['total' => 1, 'actions' => [], 'threats' => [], 'daily' => []]], 'last_success_at' => now()]);

        $this->assertSame('egd', BarracudaEmailStats::forClient($this->clientA)['source']);

        // The API failed on its last read: use the report.
        BarracudaEgdAccount::first()->update(['last_error' => 'boom']);
        $stats = BarracudaEmailStats::forClient($this->clientA);
        $this->assertSame('report', $stats['source']);
        $this->assertSame(['Inbound email scanned'], array_column($stats['widgets'], 'name'));

        // API switched off: report. No email widgets at all: nothing.
        $this->egd(['enabled' => false]);
        BarracudaEgdAccount::first()->update(['last_error' => null]);
        $this->assertSame('report', BarracudaEmailStats::forClient($this->clientA)['source']);
        $a->reports()->update(['widgets' => [['name' => 'Unrelated', 'data' => [1]]]]);
        $this->assertNull(BarracudaEmailStats::forClient($this->clientA));
    }

    public function test_egd_statistics_never_cross_clients(): void
    {
        $this->egd();
        $this->account($this->clientA, '1001', 'Acme');
        $this->account($this->clientB, '1002', 'Beta');
        BarracudaEgdAccount::create(['account_id' => '1002', 'client_id' => $this->clientB->id, 'name' => 'Beta', 'statistics' => ['period' => '24h', 'count' => 30, 'inbound' => ['total' => 777, 'actions' => ['allowed' => 777], 'threats' => [], 'daily' => []], 'outbound' => ['total' => 0, 'actions' => [], 'threats' => [], 'daily' => []]], 'last_success_at' => now()]);

        $this->assertNotSame('egd', BarracudaEmailStats::forClient($this->clientA)['source'] ?? null);
        $this->assertSame(777, BarracudaEmailStats::forClient($this->clientB)['egd']['inbound']['total']);

        $user = $this->customer($this->clientA);
        $this->actingAs($user)->get(route('barracuda.index'))->assertOk()->assertDontSee('777');
    }

    public function test_egd_account_with_a_different_id_can_be_mapped_explicitly(): void
    {
        $this->egd();
        $egd = BarracudaEgdAccount::create(['account_id' => '5555', 'name' => 'Different id', 'statistics' => ['period' => '24h', 'count' => 30, 'inbound' => ['total' => 9, 'actions' => [], 'threats' => [], 'daily' => []], 'outbound' => ['total' => 0, 'actions' => [], 'threats' => [], 'daily' => []]], 'last_success_at' => now()]);
        $this->account($this->clientA, '1001', 'Acme');

        $this->actingAs($this->admin())->postJson(route('admin.barracuda.egd.map', $egd), ['client' => $this->clientA->id])->assertOk()->assertJsonPath('ok', true);

        $this->assertSame(9, BarracudaEmailStats::forClient($this->clientA)['egd']['inbound']['total']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.mapping.confirmed']);
    }

    public function test_unconfigured_api_test_button_explains_instead_of_calling(): void
    {
        Http::preventStrayRequests();
        $this->actingAs($this->admin())->post(route('admin.barracuda.settings.egd.test'))->assertSessionHas('barracuda_error');
        $this->expectException(BarracudaException::class);
        app(EgdClient::class)->test();
    }
}
