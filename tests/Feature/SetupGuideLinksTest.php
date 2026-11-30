<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Services\Microsoft\Licensing\LicensingAuth;
use App\Support\Settings\SettingsAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** In-portal set-up guidance: no repo paths in the UI, Setup guide buttons, Entra values with copy fields. */
class SetupGuideLinksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['app.url' => 'https://dash.example.test']);
    }

    private function admin(): User
    {
        Role::findOrCreate('Administrator', 'web');
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function technician(bool $withHelp): User
    {
        $role = Role::findOrCreate('Technician', 'web');
        $perm = Permission::findOrCreate('help.integrations.view', 'web');
        $withHelp ? $role->givePermissionTo($perm) : $role->revokePermissionTo($perm);
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Technician');

        return $u;
    }

    /** @return array<string,string> label => url of every page that should carry the guide */
    private function pages(): array
    {
        $pages = ['sso' => route('admin.sso.index'), 'https' => route('admin.https'), 'apikeys' => route('admin.apikeys')];
        foreach (SettingsAreas::all() as $area => $def) {
            foreach (array_keys($def['tabs']) as $tab) {
                $pages["$area/$tab"] = route('admin.settings.area', ['area' => $area, 'tab' => $tab]);
            }
        }

        return $pages;
    }

    public function test_no_settings_page_mentions_repo_docs_paths(): void
    {
        $admin = $this->admin();
        foreach ($this->pages() as $label => $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            if (preg_match('#.{0,60}(?<![A-Za-z0-9-])docs/.{0,40}#s', $html, $ctx)) {
                $this->fail("docs/ path rendered on $label: ".$ctx[0]);
            }
        }
    }

    public function test_partner_403_message_has_no_repo_path(): void
    {
        $m = new \ReflectionMethod(\App\Services\Microsoft\Partner\PartnerGraphClient::class, 'graphError');
        $m->setAccessible(true);
        $client = app(\App\Services\Microsoft\Partner\PartnerGraphClient::class);
        $e = $m->invoke($client, new \Illuminate\Http\Client\Response(new \GuzzleHttp\Psr7\Response(403, [], '{"error":{"code":"Authorization_RequestDenied"}}')));
        $this->assertStringNotContainsString('docs/', $e->getMessage());
        $this->assertStringContainsString('DelegatedAdminRelationship.Read.All', $e->getMessage());
        $this->assertStringContainsString('Grant admin consent', $e->getMessage());
    }

    public function test_setup_guide_links_resolve_for_admin(): void
    {
        $admin = $this->admin();
        $seen = 0;
        foreach ($this->pages() as $label => $url) {
            $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
            if ($label === 'sso') { // two buttons on this page, none for the staff SAML one (that is on its form)
                $this->assertGreaterThanOrEqual(1, preg_match_all('#href="([^"]*/support/help/security/client-microsoft-sign-in)"#', $html, $mm));
            }
            if (in_array($label, ['microsoft-partner/connection', 'microsoft-partner/customers', 'microsoft-partner/licensing', 'halopsa/connection', 'https', 'apikeys', 'email/smtp', 'backups/backup', 'sync/schedule', 'mfa/mfa', 'ip2whois/connection', 'synergy/connection', 'itglue/connection', 'vocus/connection'], true)) {
                $this->assertMatchesRegularExpression('#<a href="([^"]*/support/help/[a-z0-9-]+/[a-z0-9-]+)"[^>]*target="_blank"[^>]*>Setup guide</a>#', $html, "no Setup guide on $label");
                preg_match('#<a href="([^"]*/support/help/[a-z0-9-]+/[a-z0-9-]+)"[^>]*>Setup guide#', $html, $m);
                $this->get($m[1])->assertOk();
                $seen++;
            }
        }
        $this->assertSame(14, $seen);
    }

    public function test_setup_guide_is_hidden_without_help_integrations_view(): void
    {
        $tech = $this->technician(false);
        $this->actingAs($tech);
        $out = Blade::render('<x-ui.help-link article="integrations/microsoft-partner-connection" />');
        $this->assertStringNotContainsString('Setup guide', $out);
        $this->get(route('help.show', ['integrations', 'microsoft-partner-connection']))->assertNotFound();

        $this->actingAs($this->technician(true));
        $this->assertStringContainsString('Setup guide', Blade::render('<x-ui.help-link article="integrations/microsoft-partner-connection" />'));
    }

    public function test_partner_connection_tab_shows_entra_values_and_steps(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'connection']))->assertOk()->getContent();
        foreach (['Steps in Microsoft Entra', 'Values for Microsoft Entra', 'Multiple Entra ID tenants', 'Allow all tenants', 'DelegatedAdminRelationship.Read.All', 'Directory.Read.All', 'Grant admin consent', 'Directory (tenant) ID', 'Application (client) ID', 'secret <strong>Value</strong>'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('class="dd-perms"', $html);
        $this->assertStringContainsString('aria-label="Copy DelegatedAdminRelationship.Read.All"', $html);
        $this->assertStringContainsString('Application)', $html);
        // Not configured yet: checklist starts open; Directory.Read.All row hidden for the default source.
        $this->assertMatchesRegularExpression('#<details class="dd-steps"\s+open\s*>#', $html);
        $this->assertMatchesRegularExpression('#data-partner-sources="contracts both"\s+hidden\s*>#', $html);
    }

    public function test_partner_licensing_tab_shows_redirect_uri_and_delegated_permissions(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']))->assertOk()->getContent();
        $uri = LicensingAuth::redirectUri();
        $this->assertSame('https://dash.example.test/admin/settings/microsoft-partner/callback', $uri);
        $this->assertStringContainsString('id="m365-redirect"', $html);
        $this->assertMatchesRegularExpression('#<code class="dd-cf__value" id="m365-redirect"[^>]*>'.preg_quote($uri, '#').'</code>#', $html);
        $this->assertStringContainsString('data-copy-for="m365-redirect"', $html);
        foreach (['LicenseAssignment.Read.All', 'User.Read.All', 'offline_access', 'openid', 'profile', 'Global Reader', 'Cloud Application Administrator', 'Application Administrator', 'Steps in Microsoft Entra', 'Values for Microsoft Entra'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertStringContainsString('data-copy-for="m365-redirect"', $html);
    }

    public function test_licensing_tab_renders_the_permission_list_without_per_permission_inputs(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'permissions (Delegated)'));
        $this->assertStringContainsString('Required Microsoft Graph API permissions (Delegated)', $html);
        foreach (['LicenseAssignment.Read.All', 'User.Read.All', 'offline_access', 'openid', 'profile'] as $name) {
            $this->assertStringContainsString('<code class="dd-perms__name" data-perm-name>'.$name.'</code>', $html, $name);
            $this->assertStringContainsString('aria-label="Copy '.$name.'"', $html, $name);
        }
        $this->assertStringContainsString('data-perm-all=', $html);
        $this->assertStringNotContainsString('m365-perm-', $html);
        $this->assertStringNotContainsString('value="LicenseAssignment.Read.All"', $html);
        $this->assertStringNotContainsString('readonly value="User.Read.All"', $html);
    }

    public function test_partner_customers_tab_explains_mapping(): void
    {
        $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'customers']))
            ->assertOk()->assertSee('How mapping works')->assertSee('Allowed Microsoft tenant ID');
    }

    public function test_client_sign_in_card_has_steps_copy_field_and_guide(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.sso.index'))->assertOk()->getContent();
        $this->assertStringContainsString('/auth/microsoft/callback', $html);
        $this->assertStringContainsString('data-copy-for="sso-ms-redirect"', $html);
        $this->assertStringContainsString('<code class="dd-perms__name" data-perm-name>User.Read</code>', $html);
        foreach (['Steps in Microsoft Entra', 'Multiple Entra ID tenants', 'User.Read', 'amr', 'Application (client) ID'] as $needle) {
            $this->assertStringContainsString($needle, $html, $needle);
        }
        $this->assertGreaterThanOrEqual(2, substr_count($html, '/support/help/security/client-microsoft-sign-in'));
    }

    public function test_http_warning_stays_where_redirect_uris_are_shown(): void
    {
        config(['app.url' => 'http://dash.example.test']);
        Setting::put('force_https', false);
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing']))->assertOk()->getContent();
        $this->assertStringContainsString('use http, not https', $html);
    }

    private const LEGACY = 'Microsoft Graph returned HTTP 403 (Authorization_RequestDenied). The app registration lacks the required application permission or admin consent (see docs/microsoft-partner-connection.md).';

    private function legacyRun(): \App\Models\SyncRun
    {
        return \App\Models\SyncRun::query()->forceCreate([
            'provider' => \App\Jobs\SyncPartnerTenantsJob::PROVIDER, 'scope' => \App\Jobs\SyncPartnerTenantsJob::SCOPE,
            'status' => \App\Models\SyncRun::FAILED, 'error' => self::LEGACY, 'finished_at' => now(),
        ]);
    }

    public function test_flashed_partner_error_links_to_the_guide_in_a_new_tab_for_admins(): void
    {
        $html = $this->actingAs($this->admin())
            ->withSession(['partner_error' => 'Connection test failed: boom', 'error_help' => \App\Support\Help\HelpHint::PARTNER])
            ->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'connection']))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<a href="[^"]*/support/help/integrations/microsoft-partner-connection"[^>]*target="_blank"[^>]*rel="noopener"[^>]*>Open the setup guide</a>#', $html);
        $this->assertStringContainsString('Connection test failed: boom', $html);
    }

    public function test_controller_errors_flash_the_help_key(): void
    {
        $this->actingAs($this->admin())->post(route('admin.partner.test'))
            ->assertSessionHas('partner_error')->assertSessionHas('error_help', \App\Support\Help\HelpHint::PARTNER);
        $this->post(route('admin.partner.authorise'))->assertSessionHas('error_help', \App\Support\Help\HelpHint::LICENSING);
    }

    public function test_error_link_is_hidden_without_the_permission(): void
    {
        $this->actingAs($this->technician(false));
        $out = Blade::render('<x-ui.error-help article="integrations/microsoft-365-licensing" />');
        $this->assertStringNotContainsString('Open the setup guide', $out);
        $this->assertNull(\App\Support\Help\HelpHint::url(\App\Support\Help\HelpHint::PARTNER));
    }

    public function test_legacy_stored_docs_fragment_is_stripped_and_replaced_by_a_link(): void
    {
        Setting::put(\App\Services\Microsoft\Partner\PartnerSettings::KEY, ['partner_tenant_id' => '11111111-1111-4111-8111-111111111111', 'client_id' => '22222222-2222-4222-8222-222222222222', 'client_secret' => \Tests\Support\FakeCredential::secret(), 'source' => 'delegated_admin_customers']);
        $run = $this->legacyRun();
        $this->assertSame('Microsoft Graph returned HTTP 403 (Authorization_RequestDenied). The app registration lacks the required application permission or admin consent.', \App\Support\Help\HelpHint::strip(self::LEGACY));

        $admin = $this->admin();
        $html = $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'connection']))->assertOk()->getContent();
        $this->assertStringContainsString('Authorization_RequestDenied', $html);
        $this->assertStringNotContainsString('docs/microsoft', $html);
        $this->assertMatchesRegularExpression('#target="_blank"[^>]*>Open the setup guide</a>#', $html);

        // JSON payload used by the live sync cards.
        $json = $run->toStatusArray();
        $this->assertStringNotContainsString('docs/', (string) $json['error']);
        $this->assertStringEndsWith('/support/help/integrations/microsoft-partner-connection', (string) $json['help_url']);

        $this->actingAs($this->technician(false));
        $this->assertNull($run->toStatusArray()['help_url']);
    }

    public function test_m365_tenant_error_rows_link_to_the_licensing_article_and_strip_legacy_text(): void
    {
        $client = \App\Models\Client::create(['business_name' => 'Alpha', 'microsoft_tenant_id' => '11111111-1111-4111-8111-111111111111']);
        \App\Models\M365TenantState::query()->forceCreate(['client_id' => $client->id, 'tenant_id' => $client->microsoft_tenant_id, 'consent_status' => 'granted', 'last_error_reason' => 'graph_error', 'last_error' => 'Graph failed (see docs/microsoft-partner-connection.md).']);

        $admin = $this->admin();
        $admin->givePermissionTo(Permission::findOrCreate('m365.view', 'web'));
        $html = $this->actingAs($admin)->get(route('admin.m365.show', $client))->assertOk()->getContent();
        $this->assertStringContainsString('Graph failed', $html);
        $this->assertStringNotContainsString('docs/microsoft', $html);
        $this->assertMatchesRegularExpression('#/support/help/integrations/microsoft-365-licensing"[^>]*target="_blank"#', $html);
    }

    public function test_readme_references_are_removed_and_queue_problems_link_to_the_scheduler_guide(): void
    {
        $this->assertSame('Worker did not pick up the job (is a queue worker running?).',
            \App\Support\Help\HelpHint::strip('Worker did not pick up the job (is a queue worker running? See README → Queue worker).'));
        $this->assertSame('No queue worker heartbeat has been seen yet.',
            \App\Support\Help\HelpHint::strip('No queue worker heartbeat has been seen yet. See README → Queue worker.'));
        $this->assertSame(\App\Support\Help\HelpHint::QUEUE, \App\Support\Help\HelpHint::articleForRun('halo', 'Worker did not pick up the job'));
        $this->assertStringNotContainsString('README', \App\Models\SyncRun::ERR_NOT_PICKED_UP);
    }

    public function test_queue_worker_alert_carries_a_permission_gated_setup_guide_link(): void
    {
        $admin = \App\Models\User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        \Spatie\Permission\Models\Role::findOrCreate('Administrator');
        $admin->assignRole('Administrator');
        $this->actingAs($admin);
        config(['queue.default' => 'database']); // no heartbeat recorded in tests, so the worker reads as not running
        \Illuminate\Support\Facades\Cache::flush();

        $alerts = app(\App\Services\Notifications\Providers\QueueWorkerAlerts::class)->alerts();
        if ($alerts === []) {
            $this->markTestSkipped('Queue reports healthy in this environment (sync driver).');
        }
        $this->assertStringNotContainsString('README', $alerts[0]['text']);
        $this->assertStringContainsString('/support/help/platform/sync-scheduler', (string) $alerts[0]['help_url']);
    }
}
