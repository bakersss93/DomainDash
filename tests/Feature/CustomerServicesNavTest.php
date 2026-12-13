<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Domain;
use App\Models\HostingService;
use App\Models\InternetService;
use App\Models\M365Subscription;
use App\Models\SslCertificate;
use App\Models\User;
use App\Support\CustomerServices;
use App\Support\Integrations\Integrations;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/** Customers are only offered the services their own clients have: sidebar, dashboard tiles and a quiet redirect. */
class CustomerServicesNavTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        foreach (Integrations::keys() as $k) {
            Integrations::set($k, true);
        }
    }

    private function client(string $name): Client
    {
        return Client::create(['business_name' => $name, 'microsoft_tenant_id' => '11111111-0000-4000-8000-0000000000'.str_pad((string) random_int(1, 99), 2, '0', STR_PAD_LEFT)]);
    }

    private function customer(Client $c): User
    {
        $u = User::factory()->create();
        $u->assignRole('Customer');
        $u->clients()->attach($c->id);

        return $u;
    }

    private function staff(string $role): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole($role);

        return $u;
    }

    private function give(string $service, Client $c): void
    {
        switch ($service) {
            case 'domains':
                Domain::create(['client_id' => $c->id, 'name' => 'acme-'.uniqid().'.example', 'status' => 'ok']);
                break;
            case 'ssl':
                SslCertificate::create(['client_id' => $c->id, 'cert_id' => uniqid(), 'common_name' => 'acme.example', 'status' => 'active']);
                break;
            case 'hosting':
                HostingService::create(['client_id' => $c->id, 'hoid' => uniqid(), 'username' => 'acme', 'plan' => 'Basic']);
                break;
            case 'internet':
                InternetService::create(['client_id' => $c->id, 'vocus_service_id' => 'SVC-'.uniqid(), 'service_status' => 'ACTIVE']);
                break;
            case 'm365':
                M365Subscription::create(['client_id' => $c->id, 'tenant_id' => $c->microsoft_tenant_id, 'sku_id' => uniqid(), 'sku_part_number' => 'SPB',
                    'capability_status' => 'Enabled', 'prepaid_enabled' => 5, 'consumed_units' => 1, 'synced_at' => now()]);
                break;
        }
    }

    private function html(User $u): string
    {
        return $this->actingAs($u)->get(route('dashboard'))->assertOk()->getContent();
    }

    private function navHas(string $html, string $url): bool
    {
        return str_contains($html, 'href="'.$url.'"');
    }

    public function test_nothing_is_offered_to_a_customer_with_no_services(): void
    {
        $html = $this->html($this->customer($this->client('Empty')));

        foreach ([route('admin.domains'), route('admin.services.ssls'), route('admin.services.hosting'), route('internet.index'), route('m365.index'), route('admin.m365.index'), route('admin.services.internet')] as $url) {
            $this->assertFalse($this->navHas($html, $url), $url);
        }
        $this->assertStringNotContainsString('>Services<', $html);
        $this->assertStringNotContainsString('>Domains<', $html);
    }

    public function test_customer_with_only_domains_sees_only_domains(): void
    {
        $c = $this->client('Acme');
        $this->give('domains', $c);
        $html = $this->html($this->customer($c));

        $this->assertTrue($this->navHas($html, route('admin.domains')));
        $this->assertFalse($this->navHas($html, route('admin.domains.purchase')), 'staff-only purchase link');
        $this->assertFalse($this->navHas($html, route('admin.domains.transfer.create')));
        $this->assertFalse($this->navHas($html, route('admin.services.ssls')));
        $this->assertFalse($this->navHas($html, route('admin.services.hosting')));
        $this->assertStringNotContainsString('>Services<', $html);
    }

    public function test_internet_and_m365_follow_the_same_rule(): void
    {
        $c = $this->client('Acme');
        $this->give('internet', $c);
        $this->give('m365', $c);
        $html = $this->html($this->customer($c));
        $this->assertTrue($this->navHas($html, route('internet.index')));
        $this->assertTrue($this->navHas($html, route('m365.index')));
        $this->assertFalse($this->navHas($html, route('admin.services.internet')), 'staff Internet group is not for customers');
        $this->assertFalse($this->navHas($html, route('admin.m365.index')), 'staff M365 group is not for customers');
    }

    public function test_services_owned_by_other_clients_do_not_count(): void
    {
        $mine = $this->client('Mine');
        $other = $this->client('Other');
        foreach (CustomerServices::KEYS as $k) {
            $this->give($k, $other);
        }
        $user = $this->customer($mine);
        $html = $this->html($user);

        foreach ([route('admin.domains'), route('internet.index'), route('m365.index')] as $url) {
            $this->assertFalse($this->navHas($html, $url), $url);
        }
        foreach (CustomerServices::KEYS as $k) {
            $this->assertFalse(CustomerServices::has($user, $k), $k);
        }
    }

    public function test_dashboard_tiles_only_for_owned_services(): void
    {
        $c = $this->client('Acme');
        $this->give('domains', $c);
        $html = $this->html($this->customer($c));
        $this->assertStringContainsString('>Domains<', $html);
        $this->assertStringNotContainsString('ui-stat__label">Hosting services', $html);
        $this->assertStringNotContainsString('ui-stat__label">SSL certificates', $html);
        $this->assertStringNotContainsString('ui-stat__label">Internet services', $html);
    }

    public function test_empty_customer_pages_redirect_quietly(): void
    {
        $user = $this->customer($this->client('Empty'));
        $this->actingAs($user)->get(route('admin.domains'))->assertRedirect(route('dashboard'))->assertSessionMissing('error');
        $this->actingAs($user)->get(route('internet.index'))->assertRedirect(route('dashboard'))->assertSessionMissing('error');
        $this->actingAs($user)->get(route('m365.index'))->assertRedirect(route('dashboard'));
    }

    public function test_pages_work_when_the_customer_has_the_service(): void
    {
        $c = $this->client('Acme');
        $this->give('domains', $c);
        $this->give('internet', $c);
        $user = $this->customer($c);
        $this->actingAs($user)->get(route('admin.domains'))->assertOk();
        $this->actingAs($user)->get(route('internet.index'))->assertOk();
    }

    public function test_staff_always_see_every_product_and_are_never_redirected(): void
    {
        foreach (['Administrator', 'Technician'] as $role) {
            $html = $this->html($this->staff($role));
            $this->assertTrue($this->navHas($html, route('admin.domains')), $role);
            $this->assertTrue($this->navHas($html, route('admin.services.ssls')), $role);
            $this->assertTrue($this->navHas($html, route('admin.services.hosting')), $role);
            $this->assertTrue($this->navHas($html, route('admin.services.internet')), $role);
            $this->assertTrue($this->navHas($html, route('admin.m365.index')), $role);
            $this->assertStringContainsString('>Domains<', $html);
        }
        $this->actingAs($this->staff('Administrator'))->get(route('admin.domains'))->assertOk();
    }

    public function test_services_group_hidden_when_every_product_is_off(): void
    {
        Integrations::set('synergy', false);
        Integrations::set('vocus', false);
        Integrations::set('microsoft_partner', false);
        Integrations::set('barracuda', false);
        $html = $this->html($this->staff('Administrator'));
        $this->assertStringNotContainsString('>Services<', $html);
    }
}
