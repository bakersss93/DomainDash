<?php

namespace Tests\Feature;

require_once __DIR__ . '/../Support/soap_polyfill.php';

use App\Jobs\RequeueVocusPlanBillingJob;
use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Models\VocusPlan;
use App\Support\Integrations\Integrations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** Plans <-> HaloPSA items: link from list data, friendly 403, bulk link / unlink / refresh, prices from Halo. */
class VocusPlanHaloItemTest extends TestCase
{
    use RefreshDatabase;

    private float $sell = 80.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Cache::flush();
        Queue::fake();
        Setting::put('vocus', ['access_key' => 'AK-1', 'cert_path' => 'vocus/client.p12', 'environment' => 'sandbox']);
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'client_id' => 'cid', 'api_key' => 'k-secret']);
        Setting::put(Integrations::SETTING_KEY, array_fill_keys(Integrations::keys(), true));
    }

    private function fakeHalo(bool $singleForbidden = true): void
    {
        Cache::flush();
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        $sell = $this->sell;
        Http::fake([
            'halo.example.com/auth/token*' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            'halo.example.com/api/item/*' => $singleForbidden
                ? Http::response(['message' => 'forbidden'], 403)
                : Http::response(['id' => 166, 'name' => 'NBN Fast', 'baseprice' => $sell, 'costprice' => 40]),
            'halo.example.com/api/item*' => Http::response(['record_count' => 1, 'items' => [
                ['id' => 166, 'name' => 'NBN Fast', 'internalreference' => 'NBN-F', 'baseprice' => $sell, 'costprice' => 40.5, 'isrecurringitem' => false],
            ]]),
        ]);
    }

    private function admin(): User
    {
        Role::findOrCreate('Administrator', 'web');
        $u = User::factory()->create(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');
        $u->givePermissionTo(Permission::findOrCreate('sync.run', 'web'));

        return $u;
    }

    private function plans(int $n = 3): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = VocusPlan::create(['plan_id' => "HP-$i", 'name' => "Plan $i", 'cost_price' => '1.00', 'sell_price' => '2.00', 'active' => true, 'technology' => ['FTTP', 'HFC', 'FTTC'][$i % 3]]);
        }

        return $out;
    }

    private function link(VocusPlan $plan, array $body)
    {
        return $this->actingAs($this->admin())->putJson(route('admin.settings.vocus.plans.halo-item', $plan), $body);
    }

    public function test_link_uses_list_data_when_single_item_get_is_forbidden(): void
    {
        $this->fakeHalo();
        [$plan] = $this->plans(1);

        $this->link($plan, ['halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'])->assertOk()
            ->assertJsonPath('plan.halo_item_name', 'NBN Fast')->assertJsonPath('plan.halo_item_code', 'NBN-F')
            ->assertJsonPath('plan.sell_price', '80.00')->assertJsonPath('plan.cost_price', '40.50')->assertJsonPath('plan.prices_from_halo', true);
        $plan->refresh();
        $this->assertSame(166, (int) $plan->halo_item_id);
        $this->assertNotNull($plan->halo_prices_synced_at);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/api/item/166') || str_contains($r->url(), '/api/Item/166'));
    }

    public function test_forbidden_single_get_gives_an_actionable_message_not_the_raw_error(): void
    {
        $this->fakeHalo();
        [$plan] = $this->plans(1);

        $res = $this->link($plan, ['halo_item_id' => 999])->assertStatus(422);
        $this->assertStringContainsString('permission to view Items', $res->json('error'));
        $this->assertStringNotContainsString('failed with HTTP', $res->json('error'));
        $this->assertArrayHasKey('help_url', $res->json());
        $this->assertNull($plan->fresh()->halo_item_id);
    }

    public function test_prices_follow_the_item_and_are_read_only_while_linked_manual_when_not(): void
    {
        $this->fakeHalo();
        [$plan] = $this->plans(1);
        $admin = $this->admin();
        $body = ['plan_id' => 'HP-1', 'name' => 'Plan 1', 'cost_price' => '5.00', 'sell_price' => '9.00', 'active' => true];

        // Unlinked: manual prices are saved.
        $this->actingAs($admin)->putJson(route('admin.settings.vocus.plans.update', $plan), $body)->assertOk()->assertJsonPath('plan.sell_price', '9.00');

        $this->link($plan, ['halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'])->assertOk();
        // Linked: the browser's prices are ignored (and not even required).
        $this->actingAs($admin)->putJson(route('admin.settings.vocus.plans.update', $plan), $body)->assertOk()->assertJsonPath('plan.sell_price', '80.00')->assertJsonPath('plan.cost_price', '40.50');
        $this->actingAs($admin)->putJson(route('admin.settings.vocus.plans.update', $plan), ['plan_id' => 'HP-1', 'name' => 'Renamed'])->assertOk()->assertJsonPath('plan.name', 'Renamed');

        // Unlinked again: prices stay and become editable.
        $this->actingAs($admin)->putJson(route('admin.settings.vocus.plans.halo-item', $plan), ['halo_item_id' => null])->assertOk()->assertJsonPath('plan.prices_from_halo', false);
        $this->actingAs($admin)->putJson(route('admin.settings.vocus.plans.update', $plan), array_merge($body, ['sell_price' => '12.00']))->assertOk()->assertJsonPath('plan.sell_price', '12.00');
    }

    public function test_refresh_single_plan_picks_up_the_new_halo_price(): void
    {
        $this->fakeHalo();
        [$plan] = $this->plans(1);
        $this->link($plan, ['halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'])->assertOk();

        $this->sell = 95.0;
        $this->fakeHalo();
        $this->actingAs($this->admin())->postJson(route('admin.settings.vocus.plans.halo-prices', $plan))->assertOk()
            ->assertJsonPath('updated', 1)->assertJsonPath('plan.sell_price', '95.00');
        $this->assertTrue(AuditLog::where('action', 'vocus.plan.halo_prices')->exists());

        $other = VocusPlan::create(['plan_id' => 'NL', 'name' => 'Not linked', 'cost_price' => '1', 'sell_price' => '1']);
        $this->actingAs($this->admin())->postJson(route('admin.settings.vocus.plans.halo-prices', $other))->assertStatus(422);
    }

    public function test_bulk_set_item_applies_to_selected_only_audits_once_and_queues_billing(): void
    {
        $this->fakeHalo();
        [$a, $b, $c] = $this->plans(3);

        $this->actingAs($this->admin())->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a->id, $b->id], 'action' => 'set_halo_item', 'halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'])
            ->assertOk()->assertJsonPath('changed', 2);

        $this->assertSame(166, (int) $a->fresh()->halo_item_id);
        $this->assertSame(166, (int) $b->fresh()->halo_item_id);
        $this->assertNull($c->fresh()->halo_item_id);
        $this->assertSame('80.00', $b->fresh()->sell_price);
        $this->assertSame('2.00', $c->fresh()->sell_price);
        $this->assertSame(1, AuditLog::where('action', 'vocus.plan.bulk_update')->count());
        Queue::assertPushed(RequeueVocusPlanBillingJob::class, fn ($j) => $j->planIds === [$a->id, $b->id] || (empty(array_diff($j->planIds, [$a->id, $b->id])) && count($j->planIds) === 2));
    }

    public function test_bulk_set_item_validation_and_forbidden_lookup(): void
    {
        $this->fakeHalo();
        [$a] = $this->plans(1);
        $admin = $this->admin();
        $url = route('admin.settings.vocus.plans.bulk');

        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'action' => 'set_halo_item'])->assertStatus(422);
        $res = $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'action' => 'set_halo_item', 'halo_item_id' => 12345])->assertStatus(422);
        $this->assertStringContainsString('permission to view Items', $res->json('message'));
        $this->assertNull($a->fresh()->halo_item_id);
        Queue::assertNotPushed(RequeueVocusPlanBillingJob::class);
    }

    public function test_bulk_unlink_and_refresh(): void
    {
        $this->fakeHalo();
        [$a, $b, $c] = $this->plans(3);
        $admin = $this->admin();
        $url = route('admin.settings.vocus.plans.bulk');
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, $b->id, $c->id], 'action' => 'set_halo_item', 'halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'])->assertOk();

        $this->sell = 70.0;
        $this->fakeHalo();
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, $b->id], 'action' => 'refresh_halo_prices'])->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame('70.00', $a->fresh()->sell_price);
        $this->assertSame('80.00', $c->fresh()->sell_price);

        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, $c->id], 'action' => 'unlink_halo_item'])->assertOk()->assertJsonPath('changed', 2);
        $this->assertNull($a->fresh()->halo_item_id);
        $this->assertNull($c->fresh()->halo_item_code);
        $this->assertSame(166, (int) $b->fresh()->halo_item_id);
        $this->assertSame('70.00', $a->fresh()->sell_price); // prices stay, now editable
    }

    public function test_bulk_halo_actions_are_administrator_only(): void
    {
        [$a] = $this->plans(1);
        $this->actingAs(User::factory()->create())->postJson(route('admin.settings.vocus.plans.bulk'), ['ids' => [$a->id], 'action' => 'unlink_halo_item'])->assertForbidden();
        $this->actingAs(User::factory()->create())->postJson(route('admin.settings.vocus.plans.halo-prices', $a))->assertForbidden();
    }

    public function test_edit_modal_is_grouped_into_plan_network_and_billing_sections(): void
    {
        $this->plans(1);
        $this->actingAs($this->admin())->get(route('admin.settings.area', 'vocus'))->assertOk()
            ->assertSeeInOrder(['vo-section__title">Plan<', 'vo-section__title">Network<', 'vo-section__title">Billing<'], false)
            ->assertSee('id="vo-p-halo-btn"', false)->assertSee('Refresh prices from HaloPSA')
            ->assertSee('id="vo-bulk-edit"', false)->assertSee('Edit selected plans')->assertDontSee('data-bulk="activate"', false);
    }

    public function test_edit_selected_applies_only_ticked_fields_in_one_audited_request(): void
    {
        $this->fakeHalo();
        [$a, $b, $c] = $this->plans(3);
        $before = $a->fresh()->only(['technology', 'mapping']);

        $this->actingAs($this->admin())->postJson(route('admin.settings.vocus.plans.bulk'), [
            'ids' => [$a->id, $b->id],
            'changes' => ['name' => 'Same name', 'active' => false, 'halo_mode' => 'link', 'halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast'],
        ])->assertOk()->assertJsonPath('changed', 2);

        foreach ([$a, $b] as $p) {
            $p->refresh();
            $this->assertSame('Same name', $p->name);
            $this->assertFalse($p->active);
            $this->assertSame(166, (int) $p->halo_item_id);
            $this->assertSame('80.00', $p->sell_price);
        }
        $this->assertSame($before, $a->fresh()->only(['technology', 'mapping'])); // not ticked: untouched
        $this->assertSame('Plan 3', $c->fresh()->name);
        $this->assertTrue($c->fresh()->active);

        $this->assertSame(1, AuditLog::where('action', 'vocus.plan.bulk_update')->count());
        $log = AuditLog::where('action', 'vocus.plan.bulk_update')->first();
        $this->assertStringContainsString('HP-1', json_encode($log->new_values ?? $log->toArray()));
        Queue::assertPushed(RequeueVocusPlanBillingJob::class, 1);
    }

    public function test_edit_selected_can_set_blank_technology_mapping_and_unlink_and_refresh(): void
    {
        $this->fakeHalo();
        [$a, $b] = $this->plans(2);
        $admin = $this->admin();
        $url = route('admin.settings.vocus.plans.bulk');
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, $b->id], 'changes' => ['halo_mode' => 'link', 'halo_item_id' => 166, 'halo_item_hint' => 'NBN Fast', 'mapping' => 'DEFAULT_MAP']])->assertOk();
        $this->assertSame('DEFAULT_MAP', $a->fresh()->mapping);

        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['technology' => '', 'mapping' => '']])->assertOk();
        $this->assertNull($a->fresh()->technology);
        $this->assertNull($a->fresh()->mapping);

        $this->sell = 71.0;
        $this->fakeHalo();
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, $b->id], 'changes' => ['refresh_prices' => true]])->assertOk()->assertJsonPath('changed', 2);
        $this->assertSame('71.00', $b->fresh()->sell_price);

        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['halo_mode' => 'unlink']])->assertOk();
        $this->assertNull($a->fresh()->halo_item_id);
        $this->assertSame(166, (int) $b->fresh()->halo_item_id);
    }

    public function test_edit_selected_validation(): void
    {
        $this->fakeHalo();
        [$a] = $this->plans(1);
        $admin = $this->admin();
        $url = route('admin.settings.vocus.plans.bulk');

        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => []])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['refresh_prices' => false]])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['bogus' => 1]])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['name' => '']])->assertStatus(422)->assertJsonValidationErrors('changes.name');
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['name' => str_repeat('x', 101)]])->assertStatus(422)->assertJsonValidationErrors('changes.name');
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id, 9999], 'changes' => ['active' => true]])->assertStatus(422)->assertJsonValidationErrors('ids.1');
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['technology' => 'DIALUP']])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['ids' => [$a->id], 'changes' => ['halo_mode' => 'link']])->assertStatus(422);
        $this->assertSame('Plan 1', $a->fresh()->name);
        $this->assertSame(0, AuditLog::where('action', 'vocus.plan.bulk_update')->count());
        $this->actingAs(User::factory()->create())->postJson($url, ['ids' => [$a->id], 'changes' => ['active' => true]])->assertForbidden();
    }

    public function test_speed_tier_filter_hooks_and_the_tiers_present_are_in_the_page(): void
    {
        foreach ([['A', '100/20', 100, 20], ['B', '12/1', 12, 1], ['C', 'Home Fast', 50, 20], ['D', null, null, null]] as [$id, $tier, $d, $u]) {
            VocusPlan::create(['plan_id' => $id, 'name' => "P $id", 'cost_price' => '1', 'sell_price' => '2', 'speed_tier' => $tier, 'download_mbps' => $d, 'upload_mbps' => $u]);
        }
        $html = $this->actingAs($this->admin())->get(route('admin.settings.area', 'vocus'))->assertOk()
            ->assertSee('id="vo-f-tier"', false)->assertSee('id="vo-f-tier-list"', false)->assertSee('id="vo-f-tier-clear"', false)
            ->assertSee('tierOptions', false)->assertSee('No speed set')->getContent();
        preg_match('/id="vocus-ordering-data">(.*?)<\/script>/s', $html, $m);
        $tiers = array_values(array_unique(array_filter(array_column(json_decode($m[1], true)['plans'], 'speed_tier'))));
        sort($tiers);
        $this->assertSame(['100/20', '12/1', 'Home Fast'], $tiers);
    }
}
