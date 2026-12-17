<?php

namespace Tests\Feature\Barracuda;

use App\Jobs\SyncBarracudaJob;
use App\Models\AuditLog;
use App\Models\BarracudaAccount;
use App\Models\BarracudaAlert;
use App\Models\BarracudaProduct;
use App\Models\BarracudaReport;
use App\Models\SyncRun;
use App\Services\Barracuda\BarracudaSuggester;
use App\Services\Barracuda\BarracudaSync;
use App\Services\Sync\SyncDispatcher;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

class SyncAndMappingTest extends BarracudaTestCase
{
    public function test_sync_lists_accounts_and_reads_only_the_mapped_ones(): void
    {
        $this->fakeApi();
        BarracudaAccount::create(['account_id' => '1001', 'name' => 'old', 'client_id' => $this->clientA->id]);

        $stats = app(BarracudaSync::class)->run();

        $this->assertSame(['total' => 1, 'ok' => 1, 'failed' => 0, 'skipped' => 0, 'accounts' => 2, 'egd' => null], $stats);
        $this->assertSame('Acme Pty Ltd', BarracudaAccount::where('account_id', '1001')->value('name'));
        $this->assertSame('1002', BarracudaAccount::where('account_id', '1002')->value('account_id'));
        $this->assertNull(BarracudaAccount::where('account_id', '1002')->value('client_id'));
        $this->assertSame(1, BarracudaProduct::count());
        $this->assertSame('Critical', BarracudaAlert::first()->severity);
        $this->assertSame('https://app.barracudanetworks.com/a/1', BarracudaAlert::first()->link);
        $this->assertSame(['ValueReport', 'AiRiskReport'], BarracudaReport::orderBy('id')->pluck('report')->all());
        // 1002 is not mapped: nothing was read for it.
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'accountId=1002') || str_contains($r->url(), 'product-state/1002'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.sync.completed']);
    }

    public function test_resync_keeps_product_row_ids_and_drops_products_the_api_no_longer_returns(): void
    {
        $acc = BarracudaAccount::create(['account_id' => '1001', 'name' => 'Acme', 'client_id' => $this->clientA->id]);
        $gone = BarracudaProduct::create(['barracuda_account_id' => $acc->id, 'product' => 'OLD_PRODUCT', 'state' => 'Active']);
        $this->fakeApi();

        app(BarracudaSync::class)->run();
        $first = BarracudaProduct::where('barracuda_account_id', $acc->id)->pluck('id', 'product')->all();
        app(BarracudaSync::class)->run();
        $second = BarracudaProduct::where('barracuda_account_id', $acc->id)->pluck('id', 'product')->all();

        $this->assertArrayNotHasKey('OLD_PRODUCT', $first);
        $this->assertSame($first, $second);            // upsert: ids are stable across syncs
        $this->assertSame(1, count($second));
    }

    public function test_backup_totals_are_stored_per_range_and_a_failed_extra_range_keeps_the_old_figures(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $widgets = fn (int $n) => ['widgetsData' => [['widgetName' => 'Backups by source', 'data' => [['source' => 'exchange', 'count' => $n]]], ['widgetName' => 'Data size backed up', 'data' => [['count' => 100 * $n]]]]];
        $this->fakeApi([
            self::BASE.'/v1/reports/report-data*relativeDateRange=LAST_7_DAYS*' => Http::response($widgets(7)),
            self::BASE.'/v1/reports/report-data*relativeDateRange=LAST_90_DAYS*' => Http::response($widgets(90)),
            self::BASE.'/v1/reports/report-data*' => Http::response($widgets(30)),
        ]);

        app(BarracudaSync::class)->run();
        $a = BarracudaAccount::where('account_id', '1001')->first();
        $totals = \App\Services\Barracuda\BackupTotals::forAccount($a);
        $this->assertSame([7, 30, 90], array_keys($totals));
        $this->assertSame(['Email (Exchange)' => 90], $totals[90]['sources']);
        $this->assertSame(3000, $totals[30]['size']);

        // 90 day window now fails: the old figure stays and the account still counts as synced.
        $this->fakeApi([
            self::BASE.'/v1/reports/report-data*relativeDateRange=LAST_90_DAYS*' => Http::response(['code' => 'x'], 500),
            self::BASE.'/v1/reports/report-data*relativeDateRange=LAST_7_DAYS*' => Http::response($widgets(7)),
            self::BASE.'/v1/reports/report-data*' => Http::response($widgets(31)),
        ]);
        $stats = app(BarracudaSync::class)->run();
        $this->assertSame(1, $stats['ok']);
        $totals = \App\Services\Barracuda\BackupTotals::forAccount($a);
        $this->assertSame(90, $totals[90]['total']);
        $this->assertSame(31, $totals[30]['total']);
    }

    public function test_one_failing_account_is_recorded_and_does_not_stop_the_others(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->account($this->clientB, '1002', 'Beta');
        $this->fakeApi([self::BASE.'/v1/product-state/1001' => Http::response(['code' => 'x'], 404)]);

        $stats = app(BarracudaSync::class)->run();

        $this->assertSame(2, $stats['total']);
        $this->assertSame(1, $stats['ok']);
        $this->assertSame(1, $stats['failed']);
        $a = BarracudaAccount::where('account_id', '1001')->first();
        $this->assertSame('not_found', $a->last_error_reason);
        $this->assertNotNull(BarracudaAccount::where('account_id', '1002')->first()->last_success_at);
        // The failed account keeps its previous snapshot.
        $this->assertSame(1, $a->products()->count());
    }

    public function test_a_missing_ai_risk_report_is_not_a_failure(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->fakeApi([self::BASE.'/v1/reports/report-data*' => Http::sequence()->push(['reportTitle' => 'V', 'widgetsData' => []])->push(['code' => 'NotFound'], 404)]);

        $this->assertSame(1, app(BarracudaSync::class)->run()['ok']);
    }

    public function test_job_records_a_failed_run_when_credentials_are_refused_and_skips_when_off_or_unconfigured(): void
    {
        $this->fakeApi([self::BASE.'/v1/authorization/token' => Http::response([], 401)]);
        $run = SyncRun::queue('barracuda', 'accounts');
        (new SyncBarracudaJob($run->id))->handle(app(BarracudaSync::class), app(\App\Services\Barracuda\BarracudaBilling::class));
        $this->assertSame('failed', $run->fresh()->status);
        $this->assertStringNotContainsString($this->secret, (string) $run->fresh()->error);

        \App\Support\Integrations\Integrations::set('barracuda', false);
        $run2 = SyncRun::queue('barracuda', 'accounts', 5);
        (new SyncBarracudaJob($run2->id, 5))->handle(app(BarracudaSync::class), app(\App\Services\Barracuda\BarracudaBilling::class));
        $this->assertStringContainsString('integration disabled', (string) $run2->fresh()->error);
    }

    public function test_dispatcher_queues_one_run_and_skips_when_the_integration_is_off(): void
    {
        Queue::fake();
        $dispatcher = app(SyncDispatcher::class);
        $run = $dispatcher->refreshBarracuda();
        $this->assertSame($run->id, $dispatcher->refreshBarracuda()->id);
        Queue::assertPushed(SyncBarracudaJob::class, 1);

        \App\Support\Integrations\Integrations::set('barracuda', false);
        $this->assertStringContainsString('skipped', (string) $dispatcher->refreshBarracuda(7)->error);
    }

    // ---- mapping -----------------------------------------------------------------------------------------------

    public function test_mapping_is_one_to_one_audited_and_in_place(): void
    {
        $admin = $this->admin();
        $a = BarracudaAccount::create(['account_id' => '1001', 'name' => 'Acme Pty Ltd']);
        $b = BarracudaAccount::create(['account_id' => '1002', 'name' => 'Other']);

        $this->actingAs($admin)->postJson(route('admin.barracuda.map', $a), ['client' => $this->clientA->business_name.' (#'.$this->clientA->id.')', 'rows' => [$b->id]])
            ->assertOk()->assertJsonPath('ok', true)->assertJsonPath('mapped', 1)->assertJsonStructure(['rows' => [$a->id, $b->id]]);
        $this->assertSame($this->clientA->id, $a->fresh()->client_id);

        // Mapping the same client to another account frees the first one (one account <-> one client).
        $this->actingAs($admin)->postJson(route('admin.barracuda.map', $b), ['client' => $this->clientA->id])->assertOk();
        $this->assertNull($a->fresh()->client_id);
        $this->assertSame($this->clientA->id, $b->fresh()->client_id);

        $this->actingAs($admin)->deleteJson(route('admin.barracuda.clear', $b))->assertOk();
        $this->assertNull($b->fresh()->client_id);

        $this->assertGreaterThanOrEqual(3, AuditLog::where('action', 'like', 'barracuda.mapping.%')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.mapping.confirmed']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.mapping.cleared']);
    }

    public function test_unknown_client_is_a_validation_error_and_nothing_changes(): void
    {
        $a = BarracudaAccount::create(['account_id' => '1001', 'name' => 'Acme']);
        $this->actingAs($this->admin())->postJson(route('admin.barracuda.map', $a), ['client' => 'Nobody at all'])->assertStatus(422)->assertJsonPath('ok', false);
        $this->assertNull($a->fresh()->client_id);
    }

    public function test_mapping_needs_the_manage_permission_and_the_integration_switch(): void
    {
        $a = BarracudaAccount::create(['account_id' => '1001', 'name' => 'Acme']);
        $this->actingAs($this->technician())->postJson(route('admin.barracuda.map', $a), ['client' => $this->clientA->id])->assertForbidden();
        $this->actingAs($this->customer($this->clientA))->postJson(route('admin.barracuda.map', $a), ['client' => $this->clientA->id])->assertForbidden();

        \App\Support\Integrations\Integrations::set('barracuda', false);
        $this->actingAs($this->admin())->postJson(route('admin.barracuda.map', $a), ['client' => $this->clientA->id])->assertNotFound();
        $this->assertNull($a->fresh()->client_id);
    }

    public function test_unmapping_removes_the_clients_billing_links_and_hides_the_data(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        \App\Models\BarracudaBillingLink::create(['client_id' => $this->clientA->id, 'product' => 'EGD', 'halo_recurring_invoice_id' => 700, 'halo_line_id' => 801]);

        $this->actingAs($this->admin())->deleteJson(route('admin.barracuda.clear', $a))->assertOk();

        $this->assertSame(0, \App\Models\BarracudaBillingLink::count());
        $this->assertSame(0, \App\Services\Barracuda\BarracudaOverview::customerClientIds($this->customer($this->clientA))->count());
    }

    public function test_suggestions_use_name_similarity_only_for_free_clients(): void
    {
        $s = app(BarracudaSuggester::class);
        $clients = \App\Models\Client::query()->get();

        $this->assertSame($this->clientA->id, $s->suggest('ACME Pty. Ltd.', $clients)['client']->id);
        $this->assertNull($s->suggest('Totally Different Name', $clients));
        $this->assertNull($s->suggest(null, $clients));
        $this->assertNull($s->suggest('Acme Pty Ltd', $clients->reject(fn ($c) => $c->id === $this->clientA->id)));
    }

    public function test_settings_save_keeps_secret_audits_without_secret_and_validates_portal_url(): void
    {
        $admin = $this->admin();
        $ok = ['client_id' => 'new-id', 'client_secret' => '********', 'parent_account_id' => '555', 'portal_url' => 'https://au.ess.barracudanetworks.com/'];

        $this->actingAs($admin)->post(route('admin.barracuda.settings.update'), $ok)->assertSessionHasNoErrors();
        $this->assertSame($this->secret, \App\Services\Barracuda\BarracudaSettings::clientSecret());
        $this->assertSame('555', \App\Services\Barracuda\BarracudaSettings::parentAccountId());

        $this->actingAs($admin)->post(route('admin.barracuda.settings.update'), ['portal_url' => 'https://evil.example.com/'] + $ok)->assertSessionHasErrors('portal_url');
        $this->actingAs($admin)->post(route('admin.barracuda.settings.update'), ['parent_account_id' => 'abc'] + $ok)->assertSessionHasErrors('parent_account_id');

        $log = AuditLog::where('action', 'barracuda.settings.updated')->latest('id')->first();
        $this->assertStringNotContainsString($this->secret, json_encode($log->toArray()));

        $html = $this->actingAs($admin)->get(route('admin.settings.area', ['area' => 'barracuda']))->assertOk()->getContent();
        $this->assertStringNotContainsString($this->secret, $html);
        $this->assertStringContainsString('********', $html);
    }

    public function test_connection_test_reports_success_and_failure_in_plain_words(): void
    {
        $this->fakeApi();
        $this->actingAs($this->admin())->post(route('admin.barracuda.settings.test'))->assertSessionHas('success');

        $this->fakeApi([self::BASE.'/v1/accounts/999/child-accounts' => Http::response([], 403)]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->actingAs($this->admin())->post(route('admin.barracuda.settings.test'))->assertSessionHas('barracuda_error')->assertSessionHas('error_help', \App\Support\Help\HelpHint::BARRACUDA);
    }
}
