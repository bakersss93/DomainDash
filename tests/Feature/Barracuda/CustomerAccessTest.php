<?php

namespace Tests\Feature\Barracuda;

use App\Models\BarracudaRequest;
use App\Models\Setting;
use App\Services\Barracuda\BarracudaOverview;
use App\Services\Halo\HaloPsaClient;
use App\Support\CustomerServices;
use App\Support\Integrations\Integrations;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Role;

class CustomerAccessTest extends BarracudaTestCase
{
    private function sidebar($user): string
    {
        $html = $this->actingAs($user)->get(route('dashboard'))->assertOk()->getContent();
        $this->assertSame(1, preg_match('#<aside class="sidebar".*?</aside>#s', $html, $m));

        return $m[0];
    }

    public function test_default_permissions_views_on_for_customers_requests_off_manage_and_billing_staff_only(): void
    {
        $cust = Role::findByName('Customer');
        foreach (['barracuda.view', 'barracuda.products.view', 'barracuda.alerts.view', 'barracuda.reports.view', 'barracuda.stats.view', 'barracuda.portal.link'] as $p) {
            $this->assertTrue($cust->hasPermissionTo($p), $p);
        }
        foreach (['barracuda.request.release', 'barracuda.request.report-suspicious', 'barracuda.request.allowblock', 'barracuda.request.policy', 'barracuda.manage', 'barracuda.billing'] as $p) {
            $this->assertFalse($cust->hasPermissionTo($p), $p);
        }
        $admin = Role::findByName('Administrator');
        foreach (['barracuda.manage', 'barracuda.billing', 'barracuda.request.release'] as $p) {
            $this->assertTrue($admin->hasPermissionTo($p), $p);
        }
        $this->assertTrue(Role::findByName('Technician')->hasPermissionTo('barracuda.view'));
        $this->assertFalse(Role::findByName('Technician')->hasPermissionTo('barracuda.billing'));
        $this->assertContains('barracuda.manage', \App\Support\Security\StaffPermissions::STAFF_ONLY);
        $this->assertContains('barracuda.billing', \App\Support\Security\StaffPermissions::STAFF_ONLY);
    }

    public function test_every_permission_has_a_friendly_label(): void
    {
        $labels = \App\Support\Security\PermissionLabels::all();
        foreach (\Spatie\Permission\Models\Permission::where('name', 'like', 'barracuda.%')->pluck('name') as $name) {
            $this->assertArrayHasKey($name, $labels);
        }
        $this->assertCount(12, \Spatie\Permission\Models\Permission::where('name', 'like', 'barracuda.%')->get());
    }

    public function test_permission_migration_is_idempotent_and_does_not_undo_choices(): void
    {
        $migration = require base_path('database/migrations/2026_12_13_000002_add_barracuda_permissions.php');
        Role::findByName('Customer')->givePermissionTo('barracuda.request.policy');
        Role::findByName('Customer')->revokePermissionTo('barracuda.stats.view');

        $migration->up();
        $migration->up();

        $cust = Role::findByName('Customer');
        $this->assertTrue($cust->hasPermissionTo('barracuda.request.policy'));
        $this->assertFalse($cust->hasPermissionTo('barracuda.stats.view'));
    }

    public function test_customer_sees_only_their_own_client_and_never_other_accounts(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->account($this->clientB, '1002', 'Beta');
        $user = $this->customer($this->clientA);

        // Every tab of the page counts: overview, product areas and requests.
        $html = '';
        foreach (['overview', 'email', 'backup', 'other', 'requests'] as $tab) {
            $html .= $this->actingAs($user)->get(route('barracuda.index', ['tab' => $tab]))->assertOk()->getContent();
        }
        foreach (['Alert for Acme', 'SN-1001', 'Emails scanned'] as $own) {
            $this->assertStringContainsString($own, $html);
        }
        foreach (['Alert for Beta', 'SN-1002', 'Value for Beta', '1002', 'Beta Co'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }
        // A client id of another organisation in the URL is ignored.
        $other = $this->actingAs($user)->get(route('barracuda.index', ['client' => $this->clientB->id]))->assertOk()->getContent();
        $this->assertStringNotContainsString('Alert for Beta', $other);
        $this->assertStringContainsString('Alert for Acme', $other);
    }

    public function test_each_card_needs_its_own_permission(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $user = $this->customer($this->clientA);
        $role = Role::findByName('Customer');
        $role->revokePermissionTo(['barracuda.alerts.view', 'barracuda.reports.view', 'barracuda.stats.view', 'barracuda.portal.link']);
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        $html = $this->actingAs($user->fresh())->get(route('barracuda.index'))->assertOk()->getContent();
        $this->assertStringContainsString('SN-1001', $html);
        foreach (['Alert for Acme', 'Value for Acme', 'Open alerts', 'Email statistics'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }

        $role->revokePermissionTo('barracuda.view');
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user->fresh())->get(route('barracuda.index'))->assertForbidden();
    }

    public function test_nav_and_page_only_when_the_client_is_mapped_and_has_a_product(): void
    {
        $user = $this->customer($this->clientA);
        $this->assertStringNotContainsString(route('barracuda.index'), $this->sidebar($user));
        $this->actingAs($user)->get(route('barracuda.index'))->assertRedirect(route('dashboard'));

        $a = \App\Models\BarracudaAccount::create(['account_id' => '1001', 'name' => 'Acme', 'client_id' => $this->clientA->id]);
        $this->assertFalse(CustomerServices::owns($user, 'barracuda'));
        $this->assertStringNotContainsString(route('barracuda.index'), $this->sidebar($user));

        \App\Models\BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'EGD', 'state' => 'Healthy']);
        $this->assertSame(1, BarracudaOverview::customerClientIds($user)->count());
        $this->assertStringContainsString(route('barracuda.index'), $this->sidebar($user));
        $this->actingAs($user)->get(route('dashboard'))->assertSee('Email security');
    }

    public function test_staff_are_sent_to_the_admin_page_and_customers_cannot_open_it(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $this->actingAs($this->technician())->get(route('barracuda.index'))->assertRedirect(route('admin.barracuda.index'));
        $this->actingAs($this->customer($this->clientA))->get(route('admin.barracuda.index'))->assertForbidden();
        $this->actingAs($this->customer($this->clientA))->get(route('admin.barracuda.show', $this->clientA))->assertForbidden();
    }

    public function test_deep_links_and_portal_link_render_only_for_safe_hosts_and_permission(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->alerts()->create(['severity' => 'Low', 'description' => 'Sneaky', 'link' => 'https://evil.example.com/phish', 'synced_at' => now()]);
        Setting::put(\App\Services\Barracuda\BarracudaSettings::KEY, array_replace(\App\Services\Barracuda\BarracudaSettings::all(), ['portal_url' => 'https://au.ess.barracudanetworks.com/']));
        $user = $this->customer($this->clientA);

        $html = $this->actingAs($user)->get(route('barracuda.index'))->assertOk()->getContent();
        $this->assertStringContainsString('href="https://app.barracudanetworks.com/alert/1001"', $html);
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
        $this->assertStringNotContainsString('evil.example.com', $html);
        $this->assertStringContainsString('href="https://au.ess.barracudanetworks.com/"', $html);

        // A tampered stored portal URL is never rendered.
        Setting::put(\App\Services\Barracuda\BarracudaSettings::KEY, array_replace(\App\Services\Barracuda\BarracudaSettings::all(), ['portal_url' => 'https://evil.example.com/']));
        $this->assertStringNotContainsString('evil.example.com', $this->actingAs($user)->get(route('barracuda.index'))->getContent());

        Role::findByName('Customer')->revokePermissionTo('barracuda.portal.link');
        Setting::put(\App\Services\Barracuda\BarracudaSettings::KEY, array_replace(\App\Services\Barracuda\BarracudaSettings::all(), ['portal_url' => 'https://au.ess.barracudanetworks.com/']));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->assertStringNotContainsString('au.ess.barracudanetworks.com', $this->actingAs($user->fresh())->get(route('barracuda.index'))->getContent());
    }

    public function test_alert_filters_by_severity_and_range(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->alerts()->create(['severity' => 'Low', 'alert_time' => now()->subDays(20), 'description' => 'Old low one', 'synced_at' => now()]);
        $user = $this->customer($this->clientA);

        $r = fn (array $q) => $this->actingAs($user)->get(route('barracuda.index', $q))->getContent();
        $this->assertStringContainsString('Old low one', $r(['range' => '30d']));
        $this->assertStringNotContainsString('Old low one', $r(['range' => '7d']));
        $this->assertStringNotContainsString('Alert for Acme', $r(['severity' => 'Low', 'range' => '30d']));
        $this->assertStringContainsString('Alert for Acme', $r(['severity' => 'High']));
    }

    public function test_email_statistics_show_a_friendly_state_when_nothing_is_available(): void
    {
        $a = $this->account($this->clientA, '1001', 'Acme');
        $a->reports()->update(['widgets' => [['name' => 'Unrelated', 'data' => [1]]]]);
        $this->actingAs($this->customer($this->clientA))->get(route('barracuda.index', ['tab' => 'email']))->assertOk()->assertSee('Email statistics are not available for this account');
    }

    // ---- requests ----------------------------------------------------------------------------------------------

    private function haloTicketing(): void
    {
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'ticket_type_mappings' => [['service_category' => 'Email security', 'ticket_type' => 'Service Request', 'halo_ticket_type_id' => 88]]]);
    }

    private function requester(string $perm)
    {
        $this->account($this->clientA, '1001', 'Acme');

        return $this->customer($this->clientA, [$perm]);
    }

    public function test_request_buttons_are_off_by_default_and_forms_404_without_the_permission(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $user = $this->customer($this->clientA);

        $this->actingAs($user)->get(route('barracuda.index'))->assertOk()->assertDontSee('Ask our team');
        foreach (['release', 'report-suspicious', 'allowblock', 'policy'] as $t) {
            $this->actingAs($user)->get(route('barracuda.request', $t))->assertNotFound();
            $this->mock(HaloPsaClient::class, fn ($m) => $m->shouldNotReceive('createTicket'));
            $this->actingAs($user)->post(route('barracuda.request.store', $t), ['client_id' => $this->clientA->id])->assertForbidden();
        }
    }

    public function test_release_request_creates_a_halo_ticket_for_the_own_client_and_records_history(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.release');
        $this->mock(HaloPsaClient::class, function ($m) {
            $m->shouldReceive('createTicket')->once()->withArgs(function (array $p) {
                return $p['client_id'] === 101 && $p['tickettype_id'] === 88 && str_contains($p['details'], 'Recipient: bob@acme.example')
                    && str_contains($p['details'], 'Sender: news@vendor.example') && str_contains($p['details'], 'Subject: Invoice')
                    && str_contains($p['details'], 'Date received: yesterday 9am') && str_contains($p['details'], 'Reason: I expect it');
            })->andReturn(['id' => 4242]);
        });

        $this->actingAs($user)->get(route('barracuda.request', 'release'))->assertOk()->assertSee('Recipient');
        $this->actingAs($user)->post(route('barracuda.request.store', 'release'), [
            'client_id' => $this->clientA->id, 'recipient' => 'bob@acme.example', 'sender' => 'news@vendor.example', 'subject' => 'Invoice', 'received' => 'yesterday 9am', 'reason' => 'I expect it',
        ])->assertRedirect(route('barracuda.index', ['client' => $this->clientA->id]))->assertSessionHas('status');

        $r = BarracudaRequest::first();
        $this->assertSame('release', $r->type);
        $this->assertSame('4242', $r->halo_ticket_id);
        $this->assertSame($user->id, $r->user_id);
        $this->assertDatabaseHas('audit_logs', ['action' => 'barracuda.request.release']);
        $this->actingAs($user)->get(route('barracuda.index', ['tab' => 'requests']))->assertSee('Invoice');
    }

    public function test_a_request_for_another_clients_id_is_forbidden_and_creates_nothing(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.policy');
        $this->mock(HaloPsaClient::class, fn ($m) => $m->shouldNotReceive('createTicket'));

        $this->actingAs($user)->post(route('barracuda.request.store', 'policy'), ['client_id' => $this->clientB->id, 'details' => 'x'])->assertForbidden();
        $this->assertSame(0, BarracudaRequest::count());
    }

    public function test_report_suspicious_keeps_headers_only_in_the_ticket_and_limits_their_size(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.report-suspicious');
        $headers = "Received: from mx.example\nX-Marker: HEADER-TEXT-123";
        $this->mock(HaloPsaClient::class, function ($m) use ($headers) {
            $m->shouldReceive('createTicket')->once()->withArgs(fn (array $p) => str_contains($p['details'], $headers) && str_contains($p['details'], 'What looks wrong: Looks fake'))->andReturn(['id' => 1]);
        });
        $base = ['client_id' => $this->clientA->id, 'sender' => 'a@b.example', 'subject' => 'Pay now', 'received' => 'today', 'concern' => 'Looks fake'];

        $this->actingAs($user)->post(route('barracuda.request.store', 'report-suspicious'), $base + ['headers' => $headers])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('HEADER-TEXT-123', json_encode(BarracudaRequest::first()->toArray()));

        $this->actingAs($user)->post(route('barracuda.request.store', 'report-suspicious'), $base + ['headers' => str_repeat('A', 8001)])->assertSessionHasErrors('headers');
        $this->assertSame(1, BarracudaRequest::count());
    }

    public function test_customer_text_is_escaped_in_the_ticket_but_shown_plainly_in_the_history(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.release');
        $this->mock(HaloPsaClient::class, function ($m) {
            $m->shouldReceive('createTicket')->once()->withArgs(function (array $p) {
                return str_contains($p['details'], 'Subject: Q&amp;A &lt;img src=x onerror=alert(1)&gt;')
                    && ! str_contains($p['details'], '<img')
                    && ! str_contains($p['details'], "\x07");
            })->andReturn(['id' => 7]);
        });

        $this->actingAs($user)->post(route('barracuda.request.store', 'release'), [
            'client_id' => $this->clientA->id, 'recipient' => 'bob@acme.example', 'sender' => "news@vendor.example\x07",
            'subject' => 'Q&A <img src=x onerror=alert(1)>', 'received' => 'today', 'reason' => 'x',
        ])->assertSessionHasNoErrors();

        // The stored summary is the raw text (escaped once when displayed), not double-escaped.
        $this->assertStringContainsString('Release: Q&A <img', BarracudaRequest::first()->summary);
        $this->actingAs($user)->get(route('barracuda.index', ['tab' => 'requests']))->assertSee('Release: Q&A', true)->assertDontSee('&amp;amp;', false);
    }

    public function test_allowblock_validates_choices_and_policy_needs_text(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.allowblock');
        $user->givePermissionTo('barracuda.request.policy');
        $this->mock(HaloPsaClient::class, fn ($m) => $m->shouldReceive('createTicket')->once()->withArgs(fn ($p) => str_contains($p['details'], 'Action: block') && str_contains($p['details'], 'Scope: domain') && $p['summary'] === 'Barracuda: block sender request')->andReturn([]));

        $this->actingAs($user)->post(route('barracuda.request.store', 'allowblock'), ['client_id' => $this->clientA->id, 'address' => 'x.example', 'action' => 'delete', 'scope' => 'user', 'reason' => 'r'])->assertSessionHasErrors('action');
        $this->actingAs($user)->post(route('barracuda.request.store', 'allowblock'), ['client_id' => $this->clientA->id, 'address' => 'x.example', 'action' => 'block', 'scope' => 'domain', 'reason' => 'spam'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post(route('barracuda.request.store', 'policy'), ['client_id' => $this->clientA->id, 'details' => ''])->assertSessionHasErrors('details');
    }

    public function test_request_without_a_ticket_mapping_or_halo_link_fails_politely_without_calling_halo(): void
    {
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'ticket_type_mappings' => []]);
        $user = $this->requester('barracuda.request.policy');
        $this->mock(HaloPsaClient::class, fn ($m) => $m->shouldNotReceive('createTicket'));

        $this->actingAs($user)->from(route('barracuda.request', 'policy'))->post(route('barracuda.request.store', 'policy'), ['client_id' => $this->clientA->id, 'details' => 'Please'])
            ->assertSessionHasErrors('halo');
        $this->assertSame(0, BarracudaRequest::count());
    }

    public function test_a_request_type_can_be_switched_off_for_everyone_in_settings(): void
    {
        $this->haloTicketing();
        $user = $this->requester('barracuda.request.policy');
        $this->actingAs($this->admin())->post(route('admin.barracuda.settings.requests'), ['ticket_category' => 'Email security', 'requests' => ['release' => 1]])->assertSessionHasNoErrors();

        $this->actingAs($user)->get(route('barracuda.request', 'policy'))->assertNotFound();
    }

    // ---- integration switch ------------------------------------------------------------------------------------

    public function test_switching_the_integration_off_hides_everything(): void
    {
        $this->account($this->clientA, '1001', 'Acme');
        $user = $this->customer($this->clientA);
        $tech = $this->technician();
        $admin = $this->admin();
        $this->assertStringContainsString(route('admin.barracuda.index'), $this->sidebar($tech));

        Integrations::set('barracuda', false);

        $this->assertStringNotContainsString(route('admin.barracuda.index'), $this->sidebar($tech));
        $this->assertStringNotContainsString(route('barracuda.index'), $this->sidebar($user));
        $this->actingAs($user)->get(route('barracuda.index'))->assertNotFound();
        $this->actingAs($tech)->get(route('admin.barracuda.index'))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.barracuda.index'))->assertRedirect(route('admin.settings.area', 'barracuda'));
        $this->actingAs($admin)->get(route('admin.settings.area', 'barracuda'))->assertOk();
        $this->actingAs($user)->get(route('dashboard'))->assertOk()->assertDontSee('Email security');
    }

    public function test_help_articles_follow_the_switch_and_permission(): void
    {
        $user = $this->customer($this->clientA);
        $repo = \App\Support\Help\HelpRepository::make();
        $this->assertNotNull($repo->find($user, 'services', 'viewing-email-security'));
        $this->assertNull($repo->find($user, 'services', 'barracuda-request-release'));
        Integrations::set('barracuda', false);
        $this->assertNull($repo->find($user, 'services', 'viewing-email-security'));
    }

    public function test_scheduler_entry_exists_only_while_on(): void
    {
        Setting::put('sync_schedule', ['sync_barracuda' => ['enabled' => true, 'frequency' => 'daily', 'time' => '01:00']]);
        $names = fn () => collect((function () {
            $s = new \Illuminate\Console\Scheduling\Schedule();
            \App\Console\ScheduleRegistrar::register($s);

            return $s->events();
        })())->map->description->all();

        $this->assertContains('Command: domaindash:sync-task sync-barracuda', $names());
        Integrations::set('barracuda', false);
        $this->assertNotContains('Command: domaindash:sync-task sync-barracuda', $names());
    }
}
