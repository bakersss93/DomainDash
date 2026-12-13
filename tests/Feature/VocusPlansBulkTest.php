<?php

namespace Tests\Feature;

require_once __DIR__ . '/../Support/soap_polyfill.php';

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\InternetService;
use App\Models\Setting;
use App\Models\User;
use App\Models\VocusPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Settings > Vocus > Plans: on-page table and the bulk update endpoint. */
class VocusPlansBulkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
        Setting::put('vocus', ['access_key' => 'AK-1', 'cert_path' => 'vocus/client.p12', 'environment' => 'sandbox', 'realms' => ['wba.example.com.au']]);
    }

    private function admin(): User
    {
        Role::findOrCreate('Administrator', 'web');
        $user = User::factory()->create(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $user->assignRole('Administrator');
        $user->givePermissionTo(Permission::findOrCreate('sync.run', 'web'));

        return $user;
    }

    private function makePlans(int $n, bool $active = false): array
    {
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ids[] = VocusPlan::create(['plan_id' => "BULK-$i", 'name' => "Bulk Plan $i", 'cost_price' => '10.00', 'sell_price' => '20.00', 'active' => $active, 'technology' => 'FTTP'])->id;
        }

        return $ids;
    }

    public function test_plans_tab_renders_the_table_with_all_plans(): void
    {
        $this->makePlans(46);
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', 'vocus'))->assertOk()
            ->assertSee('id="vo-plan-rows"', false)->assertSee('id="vo-bulk"', false)->assertSee('id="vocus-plan-modal"', false)
            ->assertDontSee('Manage plans')->getContent();
        preg_match('/id="vocus-ordering-data">(.*?)<\/script>/s', $html, $m);
        $this->assertCount(46, json_decode($m[1], true)['plans']);
    }

    public function test_bulk_activate_and_deactivate_only_touch_selected_ids_and_are_audited(): void
    {
        $admin = $this->admin();
        [$a, $b, $c] = $this->makePlans(3);

        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a, $b], 'action' => 'activate'])
            ->assertOk()->assertJsonPath('changed', 2)->assertJsonCount(2, 'plans');
        $this->assertTrue(VocusPlan::find($a)->active);
        $this->assertTrue(VocusPlan::find($b)->active);
        $this->assertFalse(VocusPlan::find($c)->active);

        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$b], 'action' => 'deactivate'])->assertOk();
        $this->assertTrue(VocusPlan::find($a)->active);
        $this->assertFalse(VocusPlan::find($b)->active);

        $this->assertSame(2, AuditLog::where('action', 'vocus.plan.bulk_update')->count());
    }

    public function test_bulk_set_technology_and_mapping(): void
    {
        $admin = $this->admin();
        [$a, $b] = $this->makePlans(2);
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'set_technology', 'value' => 'HFC'])->assertOk();
        $this->assertSame('HFC', VocusPlan::find($a)->technology);
        $this->assertSame('FTTP', VocusPlan::find($b)->technology);
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'set_technology', 'value' => ''])->assertOk();
        $this->assertNull(VocusPlan::find($a)->technology);
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'set_technology', 'value' => 'DIALUP'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'set_mapping', 'value' => 'NOPE'])->assertStatus(422);
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'set_mapping', 'value' => 'DEFAULT_MAP'])->assertOk();
        $this->assertSame('DEFAULT_MAP', VocusPlan::find($a)->mapping);
    }

    public function test_bulk_validation_rejects_unknown_ids_bad_actions_and_empty_selection(): void
    {
        $admin = $this->admin();
        [$a] = $this->makePlans(1);
        $url = route('admin.settings.vocus.plans.bulk');

        $this->actingAs($admin)->postJson($url, ['ids' => [$a, 99999], 'action' => 'activate'])->assertStatus(422)->assertJsonValidationErrors('ids.1');
        $this->assertFalse(VocusPlan::find($a)->active);
        $this->actingAs($admin)->postJson($url, ['ids' => [$a], 'action' => 'delete'])->assertStatus(422)->assertJsonValidationErrors('action');
        $this->actingAs($admin)->postJson($url, ['ids' => [], 'action' => 'activate'])->assertStatus(422)->assertJsonValidationErrors('ids');
        $this->actingAs($admin)->postJson($url, ['action' => 'activate'])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['ids' => ['x'], 'action' => 'activate'])->assertStatus(422);
        $this->assertSame(0, AuditLog::where('action', 'vocus.plan.bulk_update')->count());
    }

    public function test_bulk_is_administrator_only_and_requires_csrf(): void
    {
        [$a] = $this->makePlans(1);
        $url = route('admin.settings.vocus.plans.bulk');
        $this->postJson($url, ['ids' => [$a], 'action' => 'activate'])->assertUnauthorized();
        $this->actingAs(User::factory()->create())->postJson($url, ['ids' => [$a], 'action' => 'activate'])->assertForbidden();
        $this->assertFalse(VocusPlan::find($a)->active);

        // CSRF is skipped under phpunit; assert the route sits in the web group (VerifyCsrfToken) with a throttle.
        $mw = app('router')->getRoutes()->getByName('admin.settings.vocus.plans.bulk')->gatherMiddleware();
        $this->assertContains('web', $mw);
        $this->assertContains('throttle:60,1', $mw);
    }

    public function test_deactivated_plans_leave_order_choices_but_services_keep_their_plan(): void
    {
        $admin = $this->admin();
        [$a, $b] = $this->makePlans(2, true);
        $client = Client::create(['business_name' => 'Keep Co']);
        $svc = InternetService::create(['vocus_service_id' => 'DD-K', 'client_id' => $client->id, 'address_long' => '1 TEST ST MELBOURNE VIC', 'service_type' => 'FTTP',
            'plan_id' => 'BULK-1', 'vocus_plan_id' => $a, 'cost_price' => '10.00', 'sell_price' => '20.00', 'service_status' => 'ACTIVE']);

        $this->actingAs($admin)->get(route('admin.services.internet.order'))->assertSee('Bulk Plan 1')->assertSee('Bulk Plan 2');
        $this->actingAs($admin)->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a], 'action' => 'deactivate'])->assertOk();
        $this->actingAs($admin)->get(route('admin.services.internet.order'))->assertDontSee('Bulk Plan 1')->assertSee('Bulk Plan 2');

        $svc->refresh();
        $this->assertSame($a, $svc->vocus_plan_id);
        $this->assertSame('BULK-1', $svc->plan_id);
    }
}
