<?php

namespace Tests\Feature\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaProduct;
use App\Models\BarracudaProductType;
use App\Models\Setting;
use App\Services\Barracuda\BarracudaBilling;
use App\Services\Barracuda\BarracudaOverview;
use App\Services\Barracuda\BarracudaSync;
use App\Services\Notifications\SystemAlerts;
use App\Support\CustomerServices;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Settings > BarracudaONE > Products: editable names, on/off switch, billing hints, new-code discovery. */
class ProductTypesTest extends BarracudaTestCase
{
    private function url(string $suffix = ''): string
    {
        return route('admin.barracuda.products.index').$suffix;
    }

    private function type(string $code): BarracudaProductType
    {
        return BarracudaProductType::where('code', $code)->firstOrFail();
    }

    private function runMigration(): void
    {
        (require base_path('database/migrations/2026_12_14_000001_create_barracuda_product_types.php'))->up();
    }

    // ---- migration -----------------------------------------------------------------------------------------------

    public function test_migration_seeds_every_config_default_enabled_and_reviewed(): void
    {
        $this->assertSame(count(config('barracuda.products')), BarracudaProductType::count());
        $egd = $this->type('EGD');
        $this->assertSame('Email Gateway Defense', $egd->name);
        $this->assertTrue($egd->enabled);
        $this->assertSame('seeded', $egd->source);
        $this->assertFalse($egd->isNew());
        $this->assertSame(0, BarracudaProductType::whereNull('reviewed_at')->count());
    }

    public function test_migration_is_idempotent_and_moves_billing_hints_out_of_the_setting(): void
    {
        $this->type('XDR')->update(['name' => 'Renamed XDR', 'enabled' => false]);
        Setting::put(BarracudaBilling::SETTING, ['flag_unbilled' => false, 'hints' => ['EGD' => 'gateway', 'CUSTOM' => 'custom line', 'bad code!' => 'x', 'IP' => '']]);

        $this->runMigration();
        $this->runMigration();

        $this->assertSame('gateway', $this->type('EGD')->billing_hint);
        $this->assertSame('custom line', $this->type('CUSTOM')->billing_hint);
        $this->assertSame('manual', $this->type('CUSTOM')->source);
        $this->assertSame(1, BarracudaProductType::where('code', 'CUSTOM')->count());
        $this->assertNull($this->type('IP')->billing_hint);
        $this->assertFalse(BarracudaProductType::where('code', 'bad code!')->exists());
        // Existing rows are never overwritten.
        $this->assertSame('Renamed XDR', $this->type('XDR')->name);
        $this->assertFalse($this->type('XDR')->enabled);
        $this->assertSame(['flag_unbilled' => false], (array) Setting::get(BarracudaBilling::SETTING));
        $this->assertSame(count(config('barracuda.products')) + 1, BarracudaProductType::count());
    }

    // ---- CRUD ------------------------------------------------------------------------------------------------------

    public function test_only_administrators_with_manage_can_use_the_endpoints(): void
    {
        $row = $this->type('EGD');
        $tech = $this->technician();
        $this->actingAs($tech)->getJson($this->url())->assertForbidden();
        $this->actingAs($tech)->postJson($this->url(), ['code' => 'NEWONE', 'name' => 'x'])->assertForbidden();
        $this->actingAs($tech)->putJson($this->url('/'.$row->id), ['name' => 'x'])->assertForbidden();
        $this->actingAs($tech)->deleteJson($this->url('/'.$row->id))->assertForbidden();
        $cust = $this->customer($this->clientA);
        $this->actingAs($cust)->getJson($this->url())->assertForbidden();
        $this->assertSame('Email Gateway Defense', $row->fresh()->name);
    }

    public function test_list_shows_rows_counts_flags_and_searches(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->account($this->clientB, '1002', 'Beta');
        BarracudaProductType::create(['code' => 'FRESH', 'name' => 'FRESH', 'source' => 'discovered', 'enabled' => true]);
        $this->type('XDR')->update(['enabled' => false]);

        $json = $this->actingAs($this->admin())->getJson($this->url('?per_page=100'))->assertOk()->json();
        $rows = collect($json['rows'])->keyBy(fn ($r) => $r['cells']['code']);

        $this->assertSame('2 accounts', $rows['EGD']['cells']['seen']);
        $this->assertSame('0 accounts', $rows['IR']['cells']['seen']);
        $this->assertSame('New', $rows['FRESH']['flags'][0]['text']);
        $this->assertSame([], $rows['EGD']['flags']);
        $this->assertTrue($rows['XDR']['off']);
        $this->assertFalse($rows['XDR']['values']['enabled']);

        $q = $this->actingAs($this->admin())->getJson($this->url('?q=fresh'))->json();
        $this->assertSame(1, $q['total']);
    }

    public function test_create_validates_the_code_and_audits(): void
    {
        $admin = $this->admin();
        foreach (['egd', 'BAD CODE', 'A-B', str_repeat('A', 41), ''] as $bad) {
            $this->actingAs($admin)->postJson($this->url(), ['code' => $bad, 'name' => 'x'])->assertStatus(422)->assertJsonValidationErrors('code');
        }
        $this->actingAs($admin)->postJson($this->url(), ['code' => 'EGD', 'name' => 'dup'])->assertStatus(422)->assertJsonValidationErrors('code');
        $this->actingAs($admin)->postJson($this->url(), ['code' => 'NEW_ONE'])->assertStatus(422)->assertJsonValidationErrors('name');

        $res = $this->actingAs($admin)->postJson($this->url(), ['code' => 'NEW_ONE', 'name' => ' Brand new ', 'billing_hint' => 'brand', 'category' => 'EmailProtection', 'notes' => 'n', 'sort_order' => 5])->assertCreated();
        $this->assertSame('NEW_ONE', $res->json('row.cells.code'));
        $t = $this->type('NEW_ONE');
        $this->assertSame('Brand new', $t->name);
        $this->assertTrue($t->enabled);
        $this->assertSame('manual', $t->source);
        $this->assertFalse($t->isNew());
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.product_type.created']);
    }

    public function test_update_renames_toggles_clears_the_new_flag_and_audits(): void
    {
        $admin = $this->admin();
        $t = BarracudaProductType::create(['code' => 'FRESH', 'name' => 'FRESH', 'source' => 'discovered', 'enabled' => true]);
        $this->assertTrue($t->isNew());

        $this->actingAs($admin)->putJson($this->url('/'.$t->id), ['name' => ''])->assertStatus(422);
        $this->actingAs($admin)->putJson($this->url('/'.$t->id), ['name' => 'Fresh product', 'enabled' => false, 'billing_hint' => str_repeat('x', 121)])->assertStatus(422)->assertJsonValidationErrors('billing_hint');
        $res = $this->actingAs($admin)->putJson($this->url('/'.$t->id), ['name' => 'Fresh product', 'enabled' => false, 'billing_hint' => 'fresh', 'code' => 'HACK'])->assertOk();

        $t->refresh();
        $this->assertSame('FRESH', $t->code);           // the code is immutable
        $this->assertSame('Fresh product', $t->name);
        $this->assertFalse($t->enabled);
        $this->assertFalse($t->isNew());
        $this->assertSame([], $res->json('row.flags'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.product_type.updated']);

        // The row switch sends only {enabled}.
        $this->actingAs($admin)->putJson($this->url('/'.$t->id), ['enabled' => true])->assertOk();
        $this->assertTrue($t->fresh()->enabled);
        $this->assertSame('Fresh product', $t->fresh()->name);
        $this->actingAs($admin)->putJson($this->url('/99999'), ['name' => 'x'])->assertNotFound();
    }

    public function test_delete_rules(): void
    {
        $admin = $this->admin();
        $this->account($this->clientA, '1001', 'Acme');
        $manual = BarracudaProductType::create(['code' => 'MAN', 'name' => 'Manual', 'source' => 'manual']);
        $seen = BarracudaProductType::create(['code' => 'SEEN', 'name' => 'Seen', 'source' => 'discovered', 'reviewed_at' => now()]);
        BarracudaProduct::create(['barracuda_account_id' => BarracudaAccount::first()->id, 'product' => 'SEEN', 'state' => 'Healthy']);
        $disc = BarracudaProductType::create(['code' => 'DISC', 'name' => 'Disc', 'source' => 'discovered']);

        // Seeded rows can never be deleted, even when no account has them.
        $this->actingAs($admin)->deleteJson($this->url('/'.$this->type('IR')->id))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Switch it off'));
        // A code currently seen on an account cannot be deleted: suggest disabling.
        $this->actingAs($admin)->deleteJson($this->url('/'.$seen->id))->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Switch it off') && str_contains($m, '1 account'));
        $this->assertTrue(BarracudaProductType::where('code', 'SEEN')->exists());

        $this->actingAs($admin)->deleteJson($this->url('/'.$manual->id))->assertOk()->assertJson(['deleted' => true]);
        $this->actingAs($admin)->deleteJson($this->url('/'.$disc->id))->assertOk();
        $this->assertFalse(BarracudaProductType::whereIn('code', ['MAN', 'DISC'])->exists());
        $this->assertSame(2, \App\Models\AuditLog::where('action', 'barracuda.product_type.deleted')->count());
    }

    public function test_products_tab_renders_and_billing_tab_links_to_it(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'barracuda', 'tab' => 'products']))->assertOk()
            ->assertSee('barracuda-products-map', false)->assertSee('Add product');
        $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'barracuda', 'tab' => 'billing']))->assertOk()
            ->assertSee('Products tab')->assertDontSee('hints[EGD]', false);
    }

    // ---- sync discovery ----------------------------------------------------------------------------------------------

    public function test_sync_discovers_an_unknown_code_once_flags_it_new_and_alerts_administrators(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->fakeApi([self::BASE.'/v1/product-state/*' => Http::response([
            ['productName' => 'EGD', 'productCategory' => 'EmailProtection', 'productState' => 'Healthy'],
            ['productName' => 'ZZTOP', 'productCategory' => 'DataProtection', 'productState' => 'Healthy'],
        ])]);

        app(BarracudaSync::class)->run();
        app(BarracudaSync::class)->run();

        $this->assertSame(1, BarracudaProductType::where('code', 'ZZTOP')->count());
        $t = $this->type('ZZTOP');
        $this->assertSame('discovered', $t->source);
        $this->assertSame('ZZTOP', $t->name);
        $this->assertTrue($t->enabled);
        $this->assertSame('DataProtection', $t->category);
        $this->assertTrue($t->isNew());
        $this->assertSame(1, \App\Models\AuditLog::where('action', 'barracuda.product_type.discovered')->count());
        $this->assertSame('EGD', BarracudaProduct::orderBy('id')->first()->product);

        $admin = $this->admin();
        $alerts = collect(app(SystemAlerts::class)->forUser($admin))->where('key', 'barracuda-product:ZZTOP');
        $this->assertCount(1, $alerts);
        $this->assertStringContainsString('New Barracuda product code ZZTOP found', $alerts->first()['text']);
        $this->assertStringContainsString('Settings > BarracudaONE > Products', $alerts->first()['text']);
        $this->assertSame([], collect(app(SystemAlerts::class)->forUser($this->technician()))->where('key', 'barracuda-product:ZZTOP')->all());

        // Reviewing (saving) the row clears the flag and the notification.
        $this->actingAs($admin)->putJson($this->url('/'.$t->id), ['name' => 'Z Top'])->assertOk();
        $this->assertEmpty(collect(app(SystemAlerts::class)->forUser($admin))->where('key', 'barracuda-product:ZZTOP'));
    }

    public function test_known_codes_are_not_changed_by_a_sync_and_no_alert_when_the_integration_is_off(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->type('EGD')->update(['name' => 'My EGD']);
        $this->fakeApi();
        app(BarracudaSync::class)->run();
        $this->assertSame('My EGD', $this->type('EGD')->name);
        $this->assertSame(count(config('barracuda.products')), BarracudaProductType::count());

        BarracudaProductType::create(['code' => 'NEWX', 'name' => 'NEWX', 'source' => 'discovered']);
        \App\Support\Integrations\Integrations::set('barracuda', false);
        $this->assertEmpty(collect(app(SystemAlerts::class)->forUser($this->admin()))->where('key', 'barracuda-product:NEWX'));
    }

    // ---- names and disabled products everywhere ------------------------------------------------------------------------

    public function test_a_renamed_product_shows_its_new_name_in_staff_customer_and_billing_views(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        $this->type('EGD')->update(['name' => 'Mail Shield Pro']);

        $this->actingAs($this->admin())->get(route('admin.barracuda.show', $this->clientA))->assertOk()->assertSee('Mail Shield Pro')->assertDontSee('Email Gateway Defense');
        $this->actingAs($this->customer($this->clientA))->get(route('barracuda.index'))->assertOk()->assertSee('Mail Shield Pro')->assertDontSee('Email Gateway Defense');
        $this->assertSame('Mail Shield Pro', collect(BarracudaBilling::rowsFor($this->clientA))->firstWhere('product', 'EGD')['name']);
    }

    public function test_category_falls_back_to_the_api_category_and_can_be_overridden(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $p = BarracudaProduct::first();
        $this->assertSame('Email protection', $p->categoryLabel());
        $this->type('EGD')->update(['category' => 'Mail security']);
        $this->assertSame('Mail security', BarracudaProduct::first()->categoryLabel());
    }

    public function test_a_code_without_a_row_is_shown_by_code_and_stays_visible(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'BRANDNEW', 'state' => 'Healthy']);
        $this->assertSame('BRANDNEW', BarracudaProduct::where('product', 'BRANDNEW')->first()->name());
        $this->assertSame(2, BarracudaOverview::client($this->clientA)['products']->count());
    }

    public function test_a_disabled_product_is_hidden_from_staff_and_customer_views_but_its_data_is_kept(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'XDR', 'state' => 'Healthy', 'serial' => 'SN-XDR']);
        $this->type('XDR')->update(['enabled' => false]);

        $this->assertSame(['EGD'], BarracudaOverview::client($this->clientA)['products']->pluck('product')->all());
        $this->assertSame(1, BarracudaOverview::rows()->first()['products']);
        $html = $this->actingAs($this->admin())->get(route('admin.barracuda.show', $this->clientA))->assertOk()->getContent();
        $this->assertStringNotContainsString('SN-XDR', $html);
        $custHtml = $this->actingAs($this->customer($this->clientA))->get(route('barracuda.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Email Gateway Defense', $custHtml);

        // Stored data is untouched, so re-enabling shows it again immediately.
        $this->assertSame(2, BarracudaProduct::count());
        $this->type('XDR')->update(['enabled' => true]);
        $this->assertSame(2, BarracudaOverview::client($this->clientA)['products']->count());
    }

    public function test_a_sync_still_stores_data_for_a_disabled_product(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->type('EGD')->update(['enabled' => false]);
        $this->fakeApi();
        app(BarracudaSync::class)->run();
        $this->assertSame(1, BarracudaProduct::where('product', 'EGD')->count());
        $this->assertSame(0, BarracudaOverview::client($this->clientA)['products']->count());
    }

    public function test_a_disabled_product_is_left_out_of_billing_flags_and_the_unbilled_mismatch(): void
    {
        $this->fakeHalo();
        $a = $this->account($this->clientA, '1001', 'Acme');
        BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'XDR', 'state' => 'Healthy']);
        Setting::put(BarracudaBilling::SETTING, ['flag_unbilled' => true]);

        $rows = BarracudaBilling::rowsFor($this->clientA);
        $this->assertSame(['EGD', 'XDR'], collect($rows)->pluck('product')->sort()->values()->all());
        $this->assertSame(2, BarracudaBilling::flagged($rows));

        $this->type('XDR')->update(['enabled' => false]);
        $rows = BarracudaBilling::rowsFor($this->clientA);
        $this->assertSame(['EGD'], collect($rows)->pluck('product')->all());
        $this->assertSame(1, BarracudaBilling::flagged($rows));
        $this->assertSame(1, BarracudaOverview::rows('', true)->first()['billing']['unlinked']);

        // A link on a disabled product is ignored too (kept for when it comes back) and cannot be created.
        \App\Models\BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'XDR', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_synced_at' => now()]);
        $this->assertSame(['EGD'], collect(BarracudaBilling::rowsFor($this->clientA))->pluck('product')->all());
        $this->actingAs($this->admin())->putJson(route('admin.barracuda.billing.link', [$this->clientA, 'XDR']), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertStatus(422);
    }

    public function test_nav_dashboard_and_page_are_gated_when_every_product_is_disabled(): void
    {
        $user = $this->customer($this->clientA);
        $a = $this->account($this->clientA, '1001', 'Acme');
        BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'XDR', 'state' => 'Healthy']);

        $this->type('EGD')->update(['enabled' => false]);
        $this->assertTrue(CustomerServices::owns($user->fresh(), 'barracuda'), 'XDR is still enabled');
        request()->attributes->replace([]);
        $this->actingAs($user)->get(route('dashboard'))->assertSee('Email security');

        $this->type('XDR')->update(['enabled' => false]);
        request()->attributes->replace([]);   // CustomerServices caches per request
        $user = $user->fresh();
        $this->assertFalse(CustomerServices::has($user, 'barracuda'));
        $this->assertSame(0, BarracudaOverview::customerClientIds($user)->count());
        $this->actingAs($user)->get(route('barracuda.index'))->assertRedirect(route('dashboard'));
        $dash = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertStringNotContainsString(route('barracuda.index'), $dash);

        $this->type('EGD')->update(['enabled' => true]);
        request()->attributes->replace([]);
        $this->assertTrue(CustomerServices::owns($user->fresh(), 'barracuda'));
    }

    public function test_alerts_are_not_product_specific_and_stay_visible_when_products_are_disabled(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->type('EGD')->update(['enabled' => false]);

        $data = BarracudaOverview::client($this->clientA);
        $this->assertSame(1, $data['alerts']->count());
        $this->assertSame(['High' => 1], $data['alert_counts']);
        $this->assertFalse(Schema::hasColumn('barracuda_alerts', 'product'));
        $this->assertSame(1, BarracudaOverview::rows()->first()['alert_total']);
    }
}
