<?php

namespace Tests\Feature\Integrations;

use App\Console\ScheduleRegistrar;
use App\Jobs\PollVocusTransactionsJob;
use App\Jobs\SyncHaloClientsJob;
use App\Jobs\SyncItGlueOrganizationsJob;
use App\Jobs\SyncM365LicensingJob;
use App\Jobs\SyncPartnerTenantsJob;
use App\Jobs\SyncSynergyDomainsJob;
use App\Jobs\SyncVocusServicesJob;
use App\Models\ApiKey;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Domain;
use App\Models\InternetService;
use App\Models\PartnerCustomerTenant;
use App\Models\Setting;
use App\Models\SyncRun;
use App\Models\User;
use App\Services\Sync\SyncDispatcher;
use App\Support\Integrations\Integrations;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The per-integration Enable switch: switch endpoint (admin only, audited), and what disappears / stops when each
 * integration is off (nav for staff and customers, routes, sync dispatch, scheduler, API, dashboards, help).
 */
class IntegrationSwitchTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        Http::preventStrayRequests();

        $this->client = Client::create([
            'business_name' => 'Acme Pty Ltd',
            'halopsa_reference' => '101',
            'microsoft_tenant_id' => 'aaaaaaaa-1111-2222-3333-444444444444',
        ]);
    }

    // ------------------------------------------------------------------ helpers

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function technician(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Technician');

        return $u;
    }

    private function customer(): User
    {
        $u = User::factory()->create();
        $u->assignRole('Customer');
        $u->clients()->attach($this->client->id);

        return $u;
    }

    private function off(string ...$keys): void
    {
        foreach ($keys as $key) {
            Integrations::set($key, false);
        }
    }

    /** The primary navigation (sidebar) as rendered for this user. */
    private function sidebar(User $user): string
    {
        $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<aside class="sidebar".*?</aside>#s', $html, $m), 'sidebar not found');

        return $m[0];
    }

    private function internetService(): InternetService
    {
        return InternetService::create([
            'vocus_service_id' => 'SVC-1', 'client_id' => $this->client->id, 'address_long' => '1 Alpha St, Sydney NSW',
            'service_status' => 'ACTIVE', 'service_type' => 'FTTP', 'plan_id' => 'P1',
        ]);
    }

    /** @return string[] descriptions of every registered scheduler entry */
    private function scheduled(): array
    {
        $schedule = new Schedule();
        ScheduleRegistrar::register($schedule);

        return collect($schedule->events())->map(fn ($e) => (string) $e->description)->all();
    }

    private function apiKey(array $scopes): array
    {
        $gen = ApiKey::generate();
        ApiKey::create(['name' => 't', 'key_prefix' => $gen['prefix'], 'key_hash' => $gen['hash'], 'rate_limit_per_hour' => 1000, 'scopes' => $scopes, 'active' => true]);

        return ['x-api-key' => $gen['plain']];
    }

    private function assertSkippedRun(SyncRun $run): void
    {
        $this->assertSame(SyncRun::SKIPPED, $run->status);
        $this->assertStringContainsString('skipped: integration disabled', (string) $run->error);
    }

    // ------------------------------------------------------------------ registry

    public function test_registry_defaults_to_off_and_rejects_unknown_keys(): void
    {
        Setting::query()->where('key', 'integrations')->delete();

        foreach (Integrations::keys() as $key) {
            $this->assertFalse(Integrations::enabled($key), $key);
        }
        $this->assertSame(['halo', 'itglue', 'synergy', 'vocus', 'ip2whois', 'microsoft_partner', 'barracuda', 'backups'], Integrations::keys());

        Integrations::set('vocus', true);
        $this->assertTrue(Integrations::enabled('vocus'));
        $this->assertFalse(Integrations::enabled('halo'));
        $this->assertSame(['vocus' => true], array_filter((array) Setting::get('integrations')));

        $this->expectException(\InvalidArgumentException::class);
        Integrations::enabled('nope');
    }

    // ------------------------------------------------------------------ sidebar + active state

    public function test_sidebar_has_no_single_sign_on_item_but_the_settings_tile_stays(): void
    {
        $admin = $this->admin();

        $nav = $this->sidebar($admin);
        $this->assertStringNotContainsString('Single Sign-On', $nav);
        $this->assertStringNotContainsString(route('admin.sso.index'), $nav);

        $this->actingAs($admin)->get(route('admin.settings'))->assertOk()
            ->assertSee(route('admin.sso.index'), false)
            ->assertSee('Single sign-on');
    }

    public function test_settings_nav_item_is_active_on_sso_pages(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.sso.index'))->assertOk()->getContent();
        preg_match('#<aside class="sidebar".*?</aside>#s', $html, $m);

        $this->assertMatchesRegularExpression('#<a href="' . preg_quote(route('admin.settings'), '#') . '" class="nav-link active"\s+aria-current="page"\s*>#', $m[0]);
        $this->assertStringContainsString('nav-section expanded', $m[0], 'Admin group is expanded on SSO pages');
    }

    // ------------------------------------------------------------------ settings tiles

    private function tile(string $html, string $slug): string
    {
        $this->assertSame(1, preg_match('#<a class="dd-set-tile"[^>]*data-tile="' . preg_quote($slug, '#') . '">(.*?)</a>#s', $html, $m), "tile {$slug}");

        return $m[1];
    }

    public function test_tile_status_sits_in_a_footer_outside_the_title_and_description_column(): void
    {
        Integrations::replace(['halo' => true]);

        $html = $this->actingAs($this->admin())->get(route('admin.settings'))->assertOk()->getContent();
        $halo = $this->tile($html, 'halopsa');

        $this->assertSame(1, preg_match('#<span class="dd-set-tile__head">.*?</h3>\s*</span>\s*<span class="dd-set-tile__body">(.*?)</span>\s*<span class="dd-set-tile__footer" data-tile-status>(.*?)</span>\s*$#s', $halo, $m), 'head, body, footer in order');
        $this->assertStringNotContainsString('Enabled', $m[1]);
        $this->assertStringNotContainsString('Needs setup', $m[1]);
        $this->assertStringContainsString('Enabled', $m[2]);
        $this->assertStringContainsString('Needs setup', $m[2]);
        $this->assertStringNotContainsString('ui-badge', explode('dd-set-tile__footer', $halo)[0]);
    }

    public function test_tiles_show_enabled_disabled_and_needs_setup_in_one_uniform_slot(): void
    {
        Integrations::replace(['halo' => true, 'itglue' => true, 'vocus' => false]);
        Setting::put('itglue', ['api_key' => 'key-1']);        // enabled and complete
        Setting::put('smtp', ['host' => 'smtp.example.com']);   // email configured

        $html = $this->actingAs($this->admin())->get(route('admin.settings'))->assertOk()->getContent();

        $halo = $this->tile($html, 'halopsa');        // enabled, nothing entered
        $this->assertStringContainsString('Enabled', $halo);
        $this->assertStringContainsString('Needs setup', $halo);
        $this->assertStringContainsString('ui-badge--success', $halo);

        $itg = $this->tile($html, 'itglue');
        $this->assertStringContainsString('Enabled', $itg);
        $this->assertStringNotContainsString('Needs setup', $itg);

        $vocus = $this->tile($html, 'vocus');
        $this->assertStringContainsString('Disabled', $vocus);
        $this->assertStringContainsString('ui-badge--neutral', $vocus);
        $this->assertStringNotContainsString('Needs setup', $vocus);

        $this->assertStringContainsString('Enabled', $this->tile($html, 'email'));
        $this->assertStringContainsString('Disabled', $this->tile($html, 'https'));
        $this->assertStringContainsString('Disabled', $this->tile($html, 'sso'));

        // No status where it means nothing.
        foreach (['branding', 'mfa', 'sync'] as $slug) {
            $this->assertStringNotContainsString('Enabled', $this->tile($html, $slug), $slug);
            $this->assertStringNotContainsString('Disabled', $this->tile($html, $slug), $slug);
            $this->assertMatchesRegularExpression('#data-tile-status>\s*</span>#', $this->tile($html, $slug));
        }

        // Uniform markup: every tile has exactly one status slot, after the text block, whatever the title length.
        preg_match_all('#<a class="dd-set-tile".*?</a>#s', $html, $tiles);
        $this->assertCount(14, $tiles[0]);
        foreach ($tiles[0] as $tileHtml) {
            $this->assertSame(1, substr_count($tileHtml, 'data-tile-status'));
            $this->assertMatchesRegularExpression('#dd-set-tile__body.*dd-set-tile__footer#s', $tileHtml);
        }
        $this->assertStringNotContainsString('Not set up', $html);
    }

    public function test_sso_tile_is_enabled_when_a_connection_or_client_microsoft_sign_in_is_on(): void
    {
        $admin = $this->admin();
        $this->assertStringContainsString('Disabled', $this->tile($this->actingAs($admin)->get(route('admin.settings'))->getContent(), 'sso'));

        Setting::put('microsoft_signin', ['enabled' => true, 'client_id' => 'x', 'client_secret' => 'y']);
        $this->assertStringContainsString('Enabled', $this->tile($this->actingAs($admin)->get(route('admin.settings'))->getContent(), 'sso'));
    }

    public function test_backups_tile_follows_its_own_switch(): void
    {
        $admin = $this->admin();
        Setting::put('backup', ['host' => 'sftp.example.com']);

        $this->off('backups');
        $this->assertStringContainsString('Disabled', $this->tile($this->actingAs($admin)->get(route('admin.settings'))->getContent(), 'backups'));

        Integrations::set('backups', true);
        $this->assertStringContainsString('Enabled', $this->tile($this->actingAs($admin)->get(route('admin.settings'))->getContent(), 'backups'));
    }

    // ------------------------------------------------------------------ the switch itself

    public static function integrationKeys(): array
    {
        return array_map(fn ($k) => [$k], Integrations::keys());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('integrationKeys')]
    public function test_administrator_can_enable_and_disable_each_integration_and_it_is_audited(string $key): void
    {
        $admin = $this->admin();
        $this->off($key);

        $this->actingAs($admin)->post(route('admin.integrations.update', $key), ['enabled' => 1])
            ->assertRedirect(\App\Support\Settings\SettingsAreas::href(Integrations::area($key)));
        $this->assertTrue(Integrations::enabled($key));
        $log = AuditLog::where('action', 'integration.enabled')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertSame($key, $log->context['integration'] ?? null);

        $this->actingAs($admin)->post(route('admin.integrations.update', $key), ['enabled' => 0, 'confirm' => 1]);
        $this->assertFalse(Integrations::enabled($key));
        $this->assertTrue(AuditLog::where('action', 'integration.disabled')->exists());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('integrationKeys')]
    public function test_each_settings_page_has_the_enable_switch_at_the_top(string $key): void
    {
        $this->off($key);
        $html = $this->actingAs($this->admin())->get(\App\Support\Settings\SettingsAreas::href(Integrations::area($key)))->assertOk()->getContent();

        $this->assertStringContainsString('Enable ' . Integrations::name($key), $html);
        $this->assertStringContainsString('data-integration-switch="' . $key . '"', $html);
        $this->assertStringContainsString(route('admin.integrations.update', $key), $html);
        $this->assertLessThan(strpos($html, 'data-dd-tabs'), strpos($html, 'data-integration-switch'));
    }

    public function test_only_administrators_can_flip_the_switch(): void
    {
        $this->off('vocus');

        $this->actingAs($this->technician())->post(route('admin.integrations.update', 'vocus'), ['enabled' => 1])->assertForbidden();
        $this->actingAs($this->customer())->post(route('admin.integrations.update', 'vocus'), ['enabled' => 1])->assertForbidden();
        auth()->logout();
        $this->post(route('admin.integrations.update', 'vocus'), ['enabled' => 1])->assertRedirect(route('login'));

        $this->assertFalse(Integrations::enabled('vocus'));
        $this->assertFalse(AuditLog::where('action', 'integration.enabled')->exists());
    }

    public function test_unknown_integration_is_404(): void
    {
        $this->actingAs($this->admin())->post('/admin/integrations/bogus', ['enabled' => 1])->assertNotFound();
    }

    public function test_switching_synergy_off_needs_the_confirmation(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.integrations.update', 'synergy'), ['enabled' => 0])
            ->assertSessionHasErrors('confirm');
        $this->assertTrue(Integrations::enabled('synergy'));
        $this->assertFalse(AuditLog::where('action', 'integration.disabled')->exists());

        $page = $this->actingAs($admin)->get(route('admin.settings.area', 'synergy'))->getContent();
        $this->assertStringContainsString('name="confirm"', $page);

        $this->actingAs($admin)->post(route('admin.integrations.update', 'synergy'), ['enabled' => 0, 'confirm' => 1]);
        $this->assertFalse(Integrations::enabled('synergy'));
        $this->assertTrue(AuditLog::where('action', 'integration.disabled')->exists());

        // Other integrations need no confirmation.
        $this->actingAs($admin)->post(route('admin.integrations.update', 'ip2whois'), ['enabled' => 0])->assertSessionHasNoErrors();
        $this->assertFalse(Integrations::enabled('ip2whois'));
    }

    public function test_disabled_integration_settings_page_shows_only_the_connection_tab_and_keeps_credentials(): void
    {
        Setting::put('vocus', ['access_key' => 'keep-me']);
        $this->off('vocus');

        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', 'vocus'))->assertOk()->getContent();
        $this->assertStringContainsString('id="panel-connection"', $html);
        $this->assertStringNotContainsString('id="panel-plans"', $html);
        $this->assertSame('keep-me', Setting::get('vocus')['access_key']);

        Integrations::set('vocus', true);
        $this->assertStringContainsString('id="panel-plans"', $this->actingAs($this->admin())->get(route('admin.settings.area', 'vocus'))->getContent());
    }

    // ------------------------------------------------------------------ Microsoft Partner

    public function test_microsoft_partner_off_hides_m365_everywhere_and_blocks_its_routes(): void
    {
        $admin = $this->admin();
        $tech = $this->technician();
        $customer = $this->customer();
        $this->client->forceFill(['microsoft_tenant_id' => '11111111-0000-4000-8000-000000000001'])->save();
        \App\Models\M365Subscription::create(['client_id' => $this->client->id, 'tenant_id' => '11111111-0000-4000-8000-000000000001', 'sku_id' => 'sku-1',
            'sku_part_number' => 'SPB', 'capability_status' => 'Enabled', 'prepaid_enabled' => 5, 'consumed_units' => 1, 'synced_at' => now()]);

        $this->assertStringContainsString(route('admin.m365.index'), $this->sidebar($admin));
        $this->assertStringContainsString(route('m365.index'), $this->sidebar($customer));

        $this->off('microsoft_partner');

        $this->assertStringNotContainsString(route('admin.m365.index'), $this->sidebar($admin));
        $this->assertStringNotContainsString(route('admin.m365.index'), $this->sidebar($tech));
        $this->assertStringNotContainsString(route('m365.index'), $this->sidebar($customer));

        // Staff page: Administrators are sent to the settings page, everyone else gets 404.
        $this->actingAs($admin)->get(route('admin.m365.index'))->assertRedirect(route('admin.settings.area', 'microsoft-partner'))->assertSessionHas('error');
        $this->actingAs($tech)->get(route('admin.m365.index'))->assertNotFound();
        $this->actingAs($customer)->get(route('m365.index'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.m365.sync'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.partner.sync'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.partner.authorise'))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.partner.callback'))->assertRedirect(route('admin.settings.area', 'microsoft-partner'));

        // The settings page itself (and saving / testing the connection) stays available.
        $this->actingAs($admin)->get(route('admin.settings.area', 'microsoft-partner'))->assertOk();
        $this->assertNotSame(404, $this->actingAs($admin)->post(route('admin.partner.update'), [])->status());
    }

    public function test_microsoft_partner_off_skips_dispatch_jobs_and_scheduler_entries(): void
    {
        Setting::put('sync_schedule', ['sync_microsoft_partner' => ['enabled' => true, 'frequency' => 'daily', 'time' => '01:00'], 'sync_microsoft_365' => ['enabled' => true, 'frequency' => 'daily', 'time' => '01:30']]);
        $this->assertContains('Command: domaindash:sync-task sync-microsoft-partner', $this->scheduled());
        $this->assertContains('Command: domaindash:sync-task sync-microsoft-365', $this->scheduled());

        $this->off('microsoft_partner');
        $names = $this->scheduled();
        $this->assertNotContains('Command: domaindash:sync-task sync-microsoft-partner', $names);
        $this->assertNotContains('Command: domaindash:sync-task sync-microsoft-365', $names);

        Queue::fake();
        $this->assertSkippedRun(app(SyncDispatcher::class)->refreshPartnerTenants(null, true));
        $this->assertSkippedRun(app(SyncDispatcher::class)->refreshM365Licences(null, null, true));
        Queue::assertNothingPushed();

        // A job queued before the switch was turned off skips quietly (no failure, no HTTP).
        Queue::fake([]);
        app()->forgetInstance('queue');
        SyncRun::query()->delete();
        SyncPartnerTenantsJob::dispatchSync();
        SyncM365LicensingJob::dispatchSync();
        $this->assertSame(0, SyncRun::where('status', SyncRun::FAILED)->count());
        $this->assertSame(2, SyncRun::where('status', SyncRun::SKIPPED)->where('error', 'like', '%skipped: integration disabled%')->count());
    }

    public function test_client_edit_hides_tenant_mapping_but_keeps_the_tenant_id(): void
    {
        $admin = $this->admin();
        $tenant = $this->client->microsoft_tenant_id;
        PartnerCustomerTenant::create(['tenant_id' => $tenant, 'display_name' => 'Acme Partner Customer', 'default_domain' => 'acme.onmicrosoft.com', 'client_id' => $this->client->id]);

        $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertOk()
            ->assertSee('Manage mapping')->assertSee('Acme Partner Customer');

        $this->off('microsoft_partner');

        $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertOk()
            ->assertDontSee('Manage mapping')->assertDontSee('Acme Partner Customer')
            ->assertSee('name="microsoft_tenant_id"', false)->assertSee($tenant);
        $this->assertSame($tenant, $this->client->fresh()->microsoft_tenant_id);
    }

    // ------------------------------------------------------------------ Vocus

    public function test_vocus_off_hides_internet_and_blocks_routes_dispatch_scheduler_api_and_tiles(): void
    {
        $service = $this->internetService();
        $admin = $this->admin();
        $tech = $this->technician();
        $customer = $this->customer();
        $keys = $this->apiKey(['internet.read', 'internet.write']);

        $this->assertStringContainsString(route('admin.services.internet'), $this->sidebar($admin));
        $this->assertStringContainsString(route('internet.index'), $this->sidebar($customer));
        $this->assertStringContainsString('Internet services', $this->actingAs($customer)->get(route('dashboard'))->getContent());
        $this->assertContains('Queue job: poll pending Vocus transactions', $this->scheduled());

        $this->off('vocus');

        $this->assertStringNotContainsString(route('admin.services.internet'), $this->sidebar($admin));
        $this->assertStringNotContainsString(route('admin.services.internet'), $this->sidebar($tech));
        $this->assertStringNotContainsString(route('internet.index'), $this->sidebar($customer));
        $this->assertStringNotContainsString('Internet services', $this->actingAs($customer)->get(route('dashboard'))->getContent());
        $this->assertStringNotContainsString('1 Alpha St', $this->actingAs($admin)->get(route('dashboard'))->getContent());

        $this->actingAs($customer)->get(route('internet.index'))->assertNotFound();
        $this->actingAs($customer)->get(route('internet.show', $service))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.services.internet'))->assertRedirect(route('admin.settings.area', 'vocus'));
        $this->actingAs($admin)->post(route('admin.services.internet.sync'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.services.internet.poll', $service))->assertNotFound();

        $this->assertNotContains('Queue job: poll pending Vocus transactions', $this->scheduled());

        Queue::fake();
        $this->assertSkippedRun(app(SyncDispatcher::class)->refreshVocus());
        Queue::assertNothingPushed();
        Queue::fake([]);
        app()->forgetInstance('queue');
        SyncRun::query()->delete();
        SyncVocusServicesJob::dispatchSync();
        PollVocusTransactionsJob::dispatchSync();
        $this->assertSame(1, SyncRun::where('provider', 'vocus')->where('status', SyncRun::SKIPPED)->where('error', 'like', '%skipped: integration disabled%')->count());

        $this->getJson('/api/v1/services/internet', $keys)->assertNotFound()->assertJsonPath('integration', 'vocus')
            ->assertJsonPath('message', 'The Vocus Wholesale integration is switched off, so this endpoint is not available.');
        $this->postJson('/api/v1/services/internet/sync', [], $keys)->assertNotFound();
    }

    // ------------------------------------------------------------------ HaloPSA

    public function test_halo_off_hides_tickets_but_help_stays_and_stops_syncs(): void
    {
        $admin = $this->admin();
        $customer = $this->customer();
        $keys = $this->apiKey(['tickets.read', 'tickets.write']);

        $nav = $this->sidebar($customer);
        $this->assertStringContainsString(route('tickets.index'), $nav);
        $this->assertStringContainsString(route('tickets.create'), $nav);
        $this->assertContains('Queue job: mirror Halo clients', $this->scheduled());

        $this->off('halo');

        foreach ([$admin, $customer] as $user) {
            $nav = $this->sidebar($user);
            $this->assertStringNotContainsString(route('tickets.index'), $nav);
            $this->assertStringNotContainsString(route('tickets.create'), $nav);
            $this->assertStringContainsString(route('help.index'), $nav, 'Help stays');
        }

        $this->actingAs($customer)->get(route('tickets.index'))->assertNotFound();
        $this->actingAs($customer)->get(route('tickets.create'))->assertNotFound();
        $this->actingAs($customer)->post(route('tickets.store'), [])->assertNotFound();
        $this->actingAs($admin)->post('/admin/sync/halo/refresh')->assertNotFound();
        $this->actingAs($customer)->get(route('help.index'))->assertOk();
        $this->getJson('/api/v1/tickets', $keys)->assertNotFound()->assertJsonPath('integration', 'halo');

        $names = $this->scheduled();
        foreach (['Queue job: mirror Halo clients', 'Queue job: incremental Halo domain asset mirror', 'Queue job: full Halo domain asset reconcile'] as $n) {
            $this->assertNotContains($n, $names);
        }

        Queue::fake();
        $dispatcher = app(SyncDispatcher::class);
        foreach ($dispatcher->refreshHalo() as $run) {
            $this->assertSkippedRun($run);
        }
        $this->assertSkippedRun($dispatcher->pushHaloDomains());
        $this->assertSkippedRun($dispatcher->pushHaloInternetServices());
        $this->assertSkippedRun($dispatcher->pushAssets('halo', 'internet_service'));
        $this->assertSkippedRun($dispatcher->refreshHaloClient($this->client));
        $dispatcher->scheduleHaloPipeline();
        $this->assertFalse($dispatcher->queueInternetServiceBilling($this->internetService()));
        Queue::assertNothingPushed();

        Queue::fake([]);
        app()->forgetInstance('queue');
        SyncHaloClientsJob::dispatchSync();
        $this->assertSame(0, SyncRun::where('status', SyncRun::FAILED)->count());
    }

    public function test_halo_off_hides_halo_mapping_on_the_client_pages(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertSee('id="btn-halopsa-picker"', false);
        $this->actingAs($admin)->get(route('admin.clients.index'))->assertSee('id="btn-halo-import"', false);

        $this->off('halo');

        $html = $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="btn-halopsa-picker"', $html);
        $this->assertStringContainsString('name="halopsa_reference" value="101"', $html, 'stored reference is kept');
        $index = $this->actingAs($admin)->get(route('admin.clients.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="btn-halo-import"', $index);
        $this->assertSame('101', $this->client->fresh()->halopsa_reference);
    }

    // ------------------------------------------------------------------ IT Glue

    public function test_itglue_off_hides_mapping_and_skips_syncs(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertSee('id="btn-itglue-picker"', false);
        $this->assertContains('Queue job: mirror IT Glue organisations', $this->scheduled());

        $this->off('itglue');

        $this->actingAs($admin)->get(route('admin.clients.edit', $this->client))->assertOk()->assertDontSee('id="btn-itglue-picker"', false);
        $this->actingAs($admin)->getJson(route('admin.clients.itglue.search'))->assertNotFound()->assertJsonPath('integration', 'itglue');
        $this->actingAs($admin)->post('/admin/sync/itglue/refresh')->assertNotFound();
        $this->assertNotContains('Queue job: mirror IT Glue organisations', $this->scheduled());

        Queue::fake();
        $dispatcher = app(SyncDispatcher::class);
        $this->assertSkippedRun($dispatcher->refreshItGlue());
        $this->assertSkippedRun($dispatcher->pushItGlueDomains());
        $dispatcher->scheduleItGluePipeline();
        Queue::assertNothingPushed();

        Queue::fake([]);
        app()->forgetInstance('queue');
        SyncRun::query()->delete();
        SyncItGlueOrganizationsJob::dispatchSync();
        $this->assertSame(1, SyncRun::where('provider', 'itglue')->where('status', SyncRun::SKIPPED)->where('error', 'like', '%integration disabled%')->count());
    }

    // ------------------------------------------------------------------ IP2WHOIS

    public function test_ip2whois_off_makes_no_lookup_and_falls_back_gracefully(): void
    {
        Setting::put('ip2whois', ['api_key' => 'k']);
        Http::fake();
        $this->off('ip2whois');

        $result = (new \App\Services\Ip2whois\Ip2whoisClient())->lookup('example.com');

        $this->assertFalse($result['success']);
        $this->assertTrue($result['skipped']);
        $this->assertStringContainsString('skipped: integration disabled', $result['error']);
        Http::assertNothingSent();

        $admin = $this->admin();
        $this->actingAs($admin)->postJson('/admin/sync/ip2whois/domains/sync', ['items' => []])->assertNotFound();
    }

    // ------------------------------------------------------------------ Synergy Wholesale

    public function test_synergy_off_hides_domains_dns_hosting_ssl_everywhere(): void
    {
        $domain = Domain::create(['name' => 'acme-example.com', 'client_id' => $this->client->id]);
        $admin = $this->admin();
        $tech = $this->technician();
        $customer = $this->customer();
        $keys = $this->apiKey(['domains.read', 'dns.read', 'hosting.read', 'ssl.read', 'pricing.read']);

        $nav = $this->sidebar($admin);
        foreach ([route('admin.domains'), route('admin.services.hosting'), route('admin.services.ssls'), route('admin.domains.pricing')] as $url) {
            $this->assertStringContainsString($url, $nav);
        }
        $this->assertContains('Queue job: Sync Synergy domains', $this->scheduled());

        $this->off('synergy');

        foreach ([$admin, $tech, $customer] as $user) {
            $nav = $this->sidebar($user);
            foreach ([route('admin.domains'), route('admin.services.hosting'), route('admin.services.ssls'), route('admin.domains.pricing'), route('admin.domains.purchase')] as $url) {
                $this->assertStringNotContainsString($url, $nav);
            }
        }
        $this->assertStringNotContainsString('acme-example.com', $this->actingAs($customer)->get(route('dashboard'))->getContent());

        $this->actingAs($tech)->get(route('admin.domains'))->assertNotFound();
        $this->actingAs($customer)->get(route('dns.index', $domain))->assertNotFound();
        $this->actingAs($customer)->post(route('dns.store', $domain), [])->assertNotFound();
        $this->actingAs($admin)->get(route('admin.domains'))->assertRedirect(route('admin.settings.area', 'synergy'));
        $this->actingAs($admin)->get(route('admin.services.hosting'))->assertRedirect();
        $this->actingAs($admin)->get(route('admin.services.ssls'))->assertRedirect();
        $this->actingAs($admin)->post(route('admin.services.ssl.sync'))->assertNotFound();
        $this->actingAs($admin)->post(route('admin.domains.purchase.search'))->assertNotFound();

        foreach (['/api/v1/domains', "/api/v1/domains/{$domain->id}/dns", '/api/v1/services/hosting', '/api/v1/services/ssl', '/api/v1/domain-pricing'] as $url) {
            $this->getJson($url, $keys)->assertNotFound()->assertJsonPath('integration', 'synergy');
        }

        $this->assertNotContains('Queue job: Sync Synergy domains', $this->scheduled());
        Queue::fake([]);
        app()->forgetInstance('queue');
        SyncSynergyDomainsJob::dispatchSync(); // returns before any SOAP call (nothing to fake)
        $this->addToAssertionCount(1);
    }

    public function test_synergy_off_hides_system_status_balance_and_skips_the_registrar_call(): void
    {
        $this->mock(\App\Services\Synergy\SynergyWholesaleClient::class, function ($m) {
            $m->shouldReceive('balanceQuery')->never();
        });
        $this->off('synergy');

        $this->actingAs($this->admin())->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('Available Balance')->assertDontSee('Domains Not Connected to a Client');
    }

    // ------------------------------------------------------------------ system status tiles

    public function test_system_status_hides_halo_and_itglue_panels_when_off(): void
    {
        $this->mock(\App\Services\Synergy\SynergyWholesaleClient::class, fn ($m) => $m->shouldReceive('balanceQuery')->andReturn(['status' => 'OK', 'balance' => 10]));
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.dashboard'))->assertSee('Domains Not Synced to Halo')->assertSee('Domains Not Synced to ITGlue');

        $this->off('halo', 'itglue');

        $this->actingAs($admin)->get(route('admin.dashboard'))->assertOk()
            ->assertDontSee('Domains Not Synced to Halo')->assertDontSee('Domains Not Synced to ITGlue')
            ->assertSee('Domains Not Connected to a Client');
    }

    // ------------------------------------------------------------------ Backups

    public function test_scheduled_backup_only_runs_when_enabled(): void
    {
        $this->assertContains('Command: run scheduled backup', $this->scheduled());

        $this->off('backups');
        $this->assertNotContains('Command: run scheduled backup', $this->scheduled());

        $this->artisan('domaindash:backup-run')->expectsOutputToContain('skipped: integration disabled')->assertSuccessful();
    }

    // ------------------------------------------------------------------ help

    public function test_help_articles_follow_their_integration(): void
    {
        $customer = $this->customer();
        $admin = $this->admin();

        $this->actingAs($customer)->get('/support/help/services/internet-services')->assertOk();
        $this->actingAs($customer)->get('/support/help/support/raising-a-ticket')->assertOk();

        $this->off('vocus', 'halo');

        $this->actingAs($customer)->get('/support/help/services/internet-services')->assertNotFound();
        $this->actingAs($customer)->get('/support/help/support/raising-a-ticket')->assertNotFound();
        $this->actingAs($customer)->get('/support/help')->assertOk()->assertDontSee('Raising a support ticket');
        // Set-up guides stay visible to staff so they can learn how to turn the integration on.
        $this->actingAs($admin)->get('/support/help/integrations/vocus-wsm-setup')->assertOk()->assertSee('Turn it on');
        $this->actingAs($admin)->get('/support/help/integrations/halopsa-connection')->assertOk()->assertSee('Turn it on');
    }

    // ------------------------------------------------------------------ deploy backfill

    private function runBackfillMigration(): void
    {
        $migration = require base_path('database/migrations/2026_12_11_000001_backfill_integration_switches.php');
        $migration->up();
    }

    public function test_backfill_turns_on_what_is_configured_and_nothing_else(): void
    {
        Setting::query()->where('key', 'integrations')->delete();
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'client_id' => 'cid']);
        Setting::put('itglue', ['api_key' => 'k']);
        Setting::put('vocus', ['access_key' => 'a']);
        Setting::put('backup', ['host' => 'sftp.example.com']);
        Setting::put('synergy', ['reseller_id' => '1']);            // no API key: not configured
        Setting::put('microsoft_partner', ['partner_tenant_id' => 'only-this']); // incomplete

        $this->runBackfillMigration();

        $this->assertSame([
            'halo' => true, 'itglue' => true, 'synergy' => false, 'vocus' => true,
            'ip2whois' => false, 'microsoft_partner' => false, 'barracuda' => false, 'backups' => true,
        ], Integrations::all());
    }

    public function test_backfill_enables_a_fully_configured_partner_and_never_overwrites_existing_flags(): void
    {
        Setting::query()->where('key', 'integrations')->delete();
        Setting::put('microsoft_partner', ['partner_tenant_id' => 'dddddddd-1111-2222-3333-444444444444', 'client_id' => 'eeeeeeee-1111-2222-3333-444444444444', 'client_secret' => 's']);
        Setting::put('ip2whois', ['api_key' => 'k']);
        $this->runBackfillMigration();
        $this->assertTrue(Integrations::enabled('microsoft_partner'));
        $this->assertTrue(Integrations::enabled('ip2whois'));

        // Re-running (or a later deploy) must not undo the owner's choices.
        Integrations::set('ip2whois', false);
        $this->runBackfillMigration();
        $this->assertFalse(Integrations::enabled('ip2whois'));
    }

    public function test_backfill_on_a_fresh_install_leaves_everything_off(): void
    {
        Setting::query()->delete();
        $this->runBackfillMigration();

        $this->assertSame(array_fill_keys(Integrations::keys(), false), Integrations::all());
    }
}
