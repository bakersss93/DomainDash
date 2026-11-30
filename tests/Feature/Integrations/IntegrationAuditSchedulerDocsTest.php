<?php

namespace Tests\Feature\Integrations;

use App\Models\Setting;
use App\Models\User;
use App\Services\Sync\SyncDispatcher;
use App\Support\Integrations\Integrations;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/** Audit Logs Vocus view, Sync scheduler rows and the OpenAPI document follow the integration switches. */
class IntegrationAuditSchedulerDocsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
    }

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    // ---------------------------------------------------------------- audit logs

    public function test_vocus_audit_view_follows_the_switch(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.audit.index'))->assertOk()->assertSee(route('admin.audit.vocus'), false);
        $this->actingAs($admin)->get(route('admin.audit.vocus'))->assertOk();

        Integrations::set('vocus', false);

        $this->actingAs($admin)->get(route('admin.audit.index', ['tab' => 'vocus']))->assertOk()
            ->assertDontSee(route('admin.audit.vocus'), false)->assertDontSee('Vocus transactions')
            ->assertSee('Integration Outbound'); // default tab set stays
        $this->actingAs($admin)->get(route('admin.audit.vocus'))->assertRedirect(route('admin.settings.area', 'vocus'));
        $this->actingAs($admin)->getJson(route('admin.audit.vocus'))->assertNotFound();
        $this->actingAs($admin)->getJson(route('admin.audit.vocus.csv'))->assertNotFound();
        $this->actingAs($admin)->getJson(route('admin.audit.vocus.summary'))->assertNotFound();
        // History stays reachable through the main log feeds.
        $this->actingAs($admin)->getJson(route('admin.audit.data', 'outbound'))->assertOk();
    }

    // ---------------------------------------------------------------- scheduler

    private function schedulerPage(User $admin): string
    {
        return $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'sync']))->assertOk()->getContent();
    }

    public function test_disabled_integrations_rows_are_hidden_with_a_linked_note(): void
    {
        $admin = $this->admin();
        $html = $this->schedulerPage($admin);
        foreach (['sync_domains', 'sync_halo_assets', 'sync_itglue', 'sync_microsoft_partner'] as $k) {
            $this->assertStringContainsString("sync_schedule[{$k}][enabled]", $html);
        }
        $this->assertStringNotContainsString('data-sched-hidden-note', $html);

        Integrations::set('halo', false);
        Integrations::set('itglue', false);
        Integrations::set('microsoft_partner', false);
        $html = $this->schedulerPage($admin);

        foreach (['sync_halo_assets', 'sync_itglue', 'sync_microsoft_partner', 'sync_microsoft_365'] as $k) {
            $this->assertStringNotContainsString("sync_schedule[{$k}][enabled]", $html);
        }
        $this->assertStringContainsString('sync_schedule[sync_domains][enabled]', $html);
        $this->assertStringContainsString('Hidden because the integration is turned off', $html);
        foreach (['halo' => 'HaloPSA', 'itglue' => 'IT Glue', 'microsoft_partner' => 'Microsoft Partner'] as $key => $name) {
            $this->assertStringContainsString('<a href="' . route('admin.settings.area', Integrations::area($key)) . '">' . $name . '</a>', $html);
        }
        $this->assertStringNotContainsString('>Synergy Wholesale</a>', $html);
    }

    public function test_saving_the_schedule_keeps_values_of_hidden_tasks(): void
    {
        $admin = $this->admin();
        Setting::put('sync_schedule', [
            'sync_halo_assets' => ['enabled' => true, 'frequency' => 'weekly', 'time' => '04:45'],
            'sync_domains' => ['enabled' => false, 'frequency' => 'daily', 'time' => '01:30'],
        ]);
        Integrations::set('halo', false);

        $this->actingAs($admin)->post(route('admin.settings.update'), [
            'sync_schedule' => ['sync_domains' => ['enabled' => 1, 'frequency' => 'hourly', 'time' => '02:10']],
        ])->assertSessionHasNoErrors();

        $stored = Setting::get('sync_schedule');
        $this->assertSame(['enabled' => true, 'frequency' => 'weekly', 'time' => '04:45'], $stored['sync_halo_assets']);
        $this->assertSame('hourly', $stored['sync_domains']['frequency']);

        Integrations::set('halo', true);
        $this->assertStringContainsString('value="04:45"', $this->schedulerPage($admin));
    }

    public function test_sync_status_omits_disabled_integrations(): void
    {
        $status = app(SyncDispatcher::class)->status();
        $this->assertArrayHasKey('halo', $status);
        $this->assertArrayHasKey('vocus', $status);

        Integrations::set('halo', false);
        Integrations::set('vocus', false);
        $status = app(SyncDispatcher::class)->status();
        $this->assertArrayNotHasKey('halo', $status);
        $this->assertArrayNotHasKey('vocus', $status);
        $this->assertArrayHasKey('itglue', $status);
        $this->assertArrayHasKey('worker', $status);
    }

    // ---------------------------------------------------------------- OpenAPI

    public function test_openapi_documents_omit_paths_of_disabled_integrations(): void
    {
        $admin = $this->admin();

        $json = $this->actingAs($admin)->get(route('admin.apidocs.json'))->assertOk()->json();
        $this->assertArrayHasKey('/v1/tickets', $json['paths']);
        $this->assertArrayHasKey('/v1/services/internet', $json['paths']);

        Integrations::set('halo', false);
        Integrations::set('vocus', false);
        Integrations::set('synergy', false);

        $json = $this->actingAs($admin)->get(route('admin.apidocs.json'))->assertOk()->json();
        foreach (['/v1/tickets', '/v1/tickets/{ticketId}/reply', '/v1/services/internet', '/v1/domains', '/v1/domains/{domain}/dns', '/v1/services/ssl', '/v1/domain-pricing/{tld}'] as $p) {
            $this->assertArrayNotHasKey($p, $json['paths'], $p);
        }
        $this->assertArrayHasKey('/v1/clients', $json['paths']);
        $this->assertArrayHasKey('/v1/clients/{client}/domains', $json['paths']);
        $this->assertNotContains('Tickets', array_column($json['tags'], 'name'));
        $this->assertContains('Clients', array_column($json['tags'], 'name'));

        $yaml = Yaml::parse($this->actingAs($admin)->get(route('admin.apidocs.yaml'))->assertOk()->getContent());
        $this->assertArrayNotHasKey('/v1/tickets', $yaml['paths']);
        $this->assertArrayHasKey('/v1/users', $yaml['paths']);
    }

    public function test_api_keys_page_lists_the_integrations_that_are_off(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.apikeys'))->assertOk()->assertDontSee('data-api-off-note', false);

        Integrations::set('vocus', false);
        $this->actingAs($admin)->get(route('admin.apikeys'))->assertOk()
            ->assertSee('data-api-off-note', false)->assertSee('their endpoints answer 404')
            ->assertSee('<a href="' . route('admin.settings.area', 'vocus') . '">Vocus Wholesale</a>', false);
    }
}
