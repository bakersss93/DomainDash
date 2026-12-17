<?php

namespace Tests\Feature\Barracuda;

use App\Models\BarracudaBillingLink;
use App\Models\BarracudaProduct;
use App\Services\Barracuda\BarracudaBilling;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

class BillingAndStaffTest extends BarracudaTestCase
{
    private function billingStatus(string $product = 'EGD'): ?string
    {
        return collect(BarracudaBilling::rowsFor($this->clientA))->firstWhere('product', $product)['status'] ?? null;
    }

    public function test_picker_lists_only_the_clients_own_invoices_and_suggests_lines_by_hint(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        \App\Models\BarracudaProductType::where('code', 'EGD')->update(['billing_hint' => 'gateway defense']);

        $json = $this->actingAs($this->admin())->getJson(route('admin.barracuda.halo.lines', [$this->clientA, 'EGD']))->assertOk()->json();

        $this->assertSame(700, $json['invoices'][0]['id']);
        $this->assertTrue($json['invoices'][0]['lines'][0]['suggested']);
        $this->assertSame(801, $json['invoices'][0]['lines'][0]['id']);
        $this->assertFalse($json['invoices'][0]['lines'][1]['suggested']);
    }

    public function test_link_is_revalidated_against_the_clients_own_halo_records(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        $admin = $this->admin();
        $url = route('admin.barracuda.billing.link', [$this->clientA, 'EGD']);

        $this->actingAs($admin)->putJson($url, ['recurring_invoice_id' => 700, 'line_id' => 999])->assertStatus(422);
        $this->actingAs($admin)->putJson($url, ['recurring_invoice_id' => 701, 'line_id' => 801])->assertStatus(422);
        $this->assertSame(0, BarracudaBillingLink::count());

        $this->actingAs($admin)->putJson($url, ['recurring_invoice_id' => 700, 'line_id' => 801])->assertOk()->assertJsonPath('billed_quantity', 8);
        $link = BarracudaBillingLink::first();
        $this->assertSame('Email Gateway Defense per mailbox', $link->halo_line_label);
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.billing.linked']);
        $this->assertSame('linked', $this->billingStatus());
    }

    public function test_a_halo_invoice_belonging_to_another_client_is_never_offered_or_linked(): void
    {
        $this->fakeHalo(null, 202); // Halo ignores the filter and returns client B's invoice
        $this->account($this->clientA, '1001', 'Acme');
        $admin = $this->admin();

        $this->assertSame([], $this->actingAs($admin)->getJson(route('admin.barracuda.halo.lines', [$this->clientA, 'EGD']))->assertOk()->json('invoices'));
        $this->actingAs($admin)->putJson(route('admin.barracuda.billing.link', [$this->clientA, 'EGD']), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertStatus(422);
        $this->assertSame(0, BarracudaBillingLink::count());
    }

    public function test_a_product_the_client_does_not_have_cannot_be_linked_and_ids_are_validated(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        $b = $this->account($this->clientB, '1002', 'Beta');
        BarracudaProduct::create(['barracuda_account_id' => $b->id, 'product' => 'XDR', 'state' => 'Healthy']);
        $admin = $this->admin();

        $this->actingAs($admin)->putJson(route('admin.barracuda.billing.link', [$this->clientA, 'XDR']), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertStatus(422);
        $this->actingAs($admin)->putJson(route('admin.barracuda.billing.link', [$this->clientA, 'EGD']), ['recurring_invoice_id' => 'x', 'line_id' => 801])->assertStatus(422);
        $this->actingAs($admin)->getJson(route('admin.barracuda.halo.lines', [$this->clientA, 'bad product!']))->assertStatus(422);
        $this->assertSame(0, BarracudaBillingLink::count());
    }

    public function test_status_flags(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        $this->assertSame('unlinked', $this->billingStatus());

        $link = BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 8]);
        $this->assertSame('linked', $this->billingStatus());

        $link->update(['line_inactive' => true]);
        $this->assertSame('line_inactive', $this->billingStatus());

        $link->update(['line_inactive' => false]);
        $a->products()->update(['state' => 'NotActivated']);
        $this->assertSame('not_active', $this->billingStatus());

        $a->products()->update(['state' => 'Healthy', 'is_trial' => true]);
        $this->assertSame('not_active', $this->billingStatus());

        // Billed for a product Barracuda no longer reports.
        $a->products()->delete();
        $this->assertSame('not_active', $this->billingStatus());

        $this->assertSame(1, BarracudaBilling::flagged(BarracudaBilling::rowsFor($this->clientA)));
    }

    public function test_unbilled_flag_follows_the_setting_and_no_quantity_is_compared_without_a_reported_count(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        \App\Models\Setting::put(BarracudaBilling::SETTING, ['flag_unbilled' => false]);
        $this->assertSame(0, BarracudaBilling::flagged(BarracudaBilling::rowsFor($this->clientA)));
        \App\Models\Setting::put(BarracudaBilling::SETTING, ['flag_unbilled' => true]);
        $this->assertSame(1, BarracudaBilling::flagged(BarracudaBilling::rowsFor($this->clientA)));

        BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 99999]);
        $this->assertSame('linked', $this->billingStatus());
        $this->assertNull(collect(BarracudaBilling::rowsFor($this->clientA))->firstWhere('product', 'EGD')['reported']);
    }

    public function test_a_reported_user_count_enables_the_quantity_comparison_and_the_confirmed_push(): void
    {
        $this->fakeHalo();
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->reports()->update(['widgets' => [['name' => 'Protected mailboxes', 'data' => [['count' => 12]]]]]);
        BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'halo_recurring_invoice_name' => 'x', 'billed_quantity' => 8]);
        $this->assertSame('quantity_mismatch', $this->billingStatus());
        $admin = $this->admin();
        $url = route('admin.barracuda.billing.push', [$this->clientA, 'EGD']);

        $this->actingAs($admin)->post($url)->assertSessionHasErrors('confirm');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'updatelines'));

        $this->actingAs($admin)->post($url, ['confirm' => 1])->assertRedirect(route('admin.barracuda.show', $this->clientA))->assertSessionHas('status');
        Http::assertSent(function (Request $r) {
            if (! str_contains($r->url(), 'recurringinvoice/updatelines')) {
                return false;
            }
            $line = $r->data()[0];

            return $line['id'] === 801 && $line['recurring_invoice_id'] === 700 && $line['qty_order'] === 12 && $line['unit_price'] === 5;
        });
        $this->assertSame(12, BarracudaBillingLink::first()->billed_quantity);
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.billing.pushed']);
    }

    public function test_push_without_a_reported_count_does_nothing(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 8]);

        $this->actingAs($this->admin())->post(route('admin.barracuda.billing.push', [$this->clientA, 'EGD']), ['confirm' => 1])->assertSessionHas('error');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'updatelines'));
    }

    public function test_push_refuses_when_the_invoice_no_longer_belongs_to_the_client(): void
    {
        $this->fakeHalo(null, 202);
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->reports()->update(['widgets' => [['name' => 'Protected mailboxes', 'data' => [['count' => 12]]]]]);
        BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 8]);

        $this->actingAs($this->admin())->post(route('admin.barracuda.billing.push', [$this->clientA, 'EGD']), ['confirm' => 1])->assertSessionHas('error');
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'updatelines'));
    }

    public function test_refresh_marks_a_vanished_line_and_picks_up_an_inactive_one(): void
    {
        $this->fakeHalo([['id' => 801, 'item_shortdescription' => 'EGD', 'qty_order' => 3, 'isinactive' => true]]);
        $this->account($this->clientA, '1001', 'Acme');
        $l1 = BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'billed_quantity' => 8]);

        $this->assertSame(1, app(BarracudaBilling::class)->refreshClient($this->clientA));
        $this->assertSame(3, $l1->fresh()->billed_quantity);
        $this->assertTrue($l1->fresh()->line_inactive);
        $this->assertSame('line_inactive', $this->billingStatus());

        $l1->update(['halo_line_id' => 555]);
        app(BarracudaBilling::class)->refreshClient($this->clientA);
        $this->assertStringContainsString('not found', $l1->fresh()->billing_error);
    }

    // ---- permission gating and what customers never see ---------------------------------------------------------

    public function test_billing_is_staff_and_permission_gated_and_customers_never_see_it(): void
    {
        $this->fakeHalo();
        $this->account($this->clientA, '1001', 'Acme');
        BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801, 'halo_recurring_invoice_name' => 'HALO-INTERNAL-INV', 'halo_line_label' => 'HALO-LINE-LABEL', 'billed_quantity' => 99]);

        $tech = $this->technician();
        $this->actingAs($tech)->getJson(route('admin.barracuda.halo.lines', [$this->clientA, 'EGD']))->assertForbidden();
        $this->actingAs($tech)->putJson(route('admin.barracuda.billing.link', [$this->clientA, 'EGD']), ['recurring_invoice_id' => 700, 'line_id' => 801])->assertForbidden();
        $this->actingAs($tech)->post(route('admin.barracuda.billing.push', [$this->clientA, 'EGD']), ['confirm' => 1])->assertForbidden();
        $this->actingAs($tech)->delete(route('admin.barracuda.billing.unlink', [$this->clientA, 'EGD']))->assertForbidden();
        $this->assertSame(1, BarracudaBillingLink::count());
        $this->actingAs($tech)->get(route('admin.barracuda.show', $this->clientA))->assertOk()->assertDontSee('HaloPSA billing')->assertDontSee('HALO-LINE-LABEL');

        $cust = $this->customer($this->clientA);
        $cust->givePermissionTo('barracuda.billing');
        $this->actingAs($cust)->getJson(route('admin.barracuda.halo.lines', [$this->clientA, 'EGD']))->assertForbidden();

        $html = $this->actingAs($this->customer($this->clientA))->get(route('barracuda.index'))->assertOk()->getContent();
        foreach (['HALO-INTERNAL-INV', 'HALO-LINE-LABEL', 'Billing', 'billed', 'Link to a HaloPSA'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }

        $admin = $this->admin();
        $this->actingAs($admin)->get(route('admin.barracuda.show', ['client' => $this->clientA->id, 'tab' => 'billing']))->assertOk()->assertSee('HaloPSA billing')->assertSee('HALO-LINE-LABEL');
        $this->actingAs($admin)->delete(route('admin.barracuda.billing.unlink', [$this->clientA, 'EGD']))->assertRedirect();
        $this->assertSame(0, BarracudaBillingLink::count());
    }

    public function test_billing_settings_are_saved_audited_and_admin_only(): void
    {
        $payload = ['flag_unbilled' => 0, 'hints' => ['EGD' => 'ignored: hints now live on the Products tab']];
        $this->actingAs($this->technician())->post(route('admin.barracuda.settings.billing'), $payload)->assertForbidden();

        $this->actingAs($this->admin())->post(route('admin.barracuda.settings.billing'), $payload)->assertSessionHasNoErrors();
        $this->assertSame(['flag_unbilled' => false], BarracudaBilling::settings());
        $this->assertNull(\App\Models\BarracudaProductType::where('code', 'EGD')->value('billing_hint'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.billing.settings_updated']);
    }

    // ---- staff list and detail ---------------------------------------------------------------------------------

    public function test_staff_list_shows_health_alert_counts_and_billing_summary_for_billing_staff_only(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->alerts()->create(['severity' => 'Critical', 'alert_time' => now(), 'synced_at' => now()]);
        $this->account($this->clientB, '1002', 'Beta');

        $admin = $this->actingAs($this->admin())->get(route('admin.barracuda.index'))->assertOk();
        $admin->assertSee('Acme Pty Ltd')->assertSee('Beta Co')->assertSee('1 critical')->assertSee('1 high')->assertSee('HaloPSA billing comparison')->assertSee('not linked');

        $this->actingAs($this->technician())->get(route('admin.barracuda.index'))->assertOk()->assertSee('Acme Pty Ltd')->assertDontSee('HaloPSA billing comparison');
        $this->actingAs($this->technician())->get(route('admin.barracuda.index', ['q' => 'Beta']))->assertOk()->assertSee('Beta Co')->assertDontSee('Acme Pty Ltd');
    }

    public function test_staff_detail_filters_alerts_and_404s_for_an_unmapped_client(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $tech = $this->technician();

        $this->actingAs($tech)->get(route('admin.barracuda.show', $this->clientA))->assertOk()->assertSee('Alert for Acme');
        $this->actingAs($tech)->get(route('admin.barracuda.show', ['client' => $this->clientA->id, 'tab' => 'requests']))->assertOk()->assertSee('Customer requests');
        $this->actingAs($tech)->get(route('admin.barracuda.show', ['client' => $this->clientA->id, 'severity' => 'Low']))->assertOk()->assertDontSee('Alert for Acme');
        $this->actingAs($tech)->get(route('admin.barracuda.show', $this->clientB))->assertNotFound();
    }

    public function test_sync_buttons_need_the_sync_permission_and_a_configured_connection(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $this->account($this->clientA, '1001', 'Acme');
        $this->actingAs($this->technician())->post(route('admin.barracuda.sync'))->assertForbidden();
        $this->actingAs($this->admin())->post(route('admin.barracuda.sync.client', $this->clientA))->assertRedirect()->assertSessionHas('status');
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\SyncBarracudaJob::class);

        \App\Models\Setting::put('barracuda', []);
        $this->actingAs($this->admin())->post(route('admin.barracuda.sync'))->assertSessionHas('error');
    }

    public function test_settings_tabs_render_and_other_tabs_wait_for_the_switch(): void
    {
        $admin = $this->admin();
        foreach (['connection', 'accounts', 'requests', 'billing'] as $tab) {
            $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'barracuda', 'tab' => $tab]))->assertOk();
        }
        $this->actingAs($admin)->get(route('admin.settings.area', 'barracuda'))->assertSee('Enable BarracudaONE')->assertSee('au.ess.barracudanetworks.com')->assertSee('read:barracuda_one');

        \App\Support\Integrations\Integrations::set('barracuda', false);
        $html = $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'barracuda', 'tab' => 'accounts']))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="tab-accounts"', $html);
        $this->actingAs($admin)->get(route('admin.settings'))->assertOk()->assertSee('Barracuda');
    }
}
