<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Sso\SsoTestCase;
use Tests\Support\FakeCredential;

/** Users area: Staff and Clients are separate account types with their own rules. */
class UsersAccountTypeTest extends SsoTestCase
{
    private User $admin;
    private Client $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['name' => 'Ada Admin', 'two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $this->admin->assignRole('Administrator');
        $this->org = Client::create(['business_name' => 'Acme Pty']);
        $this->actingAs($this->admin);
    }

    private function user(string $name, string $role, ?Client $client = null): User
    {
        $u = User::factory()->create(['name' => $name, 'email' => strtolower(str_replace(' ', '.', $name)).'@example.test']);
        $u->assignRole($role);
        $client && $u->clients()->attach($client->id);

        return $u;
    }

    private function body(User $u, array $over = []): array
    {
        return $over + ['first_name' => 'F', 'last_name' => 'L', 'email' => $u->email, 'account_type' => 'staff', 'role' => 'Technician', 'mfa_preference' => 'enabled', 'is_active' => '1'];
    }

    // ---- tabs ------------------------------------------------------------------------------------------------

    public function test_index_has_staff_and_client_tabs_with_counts(): void
    {
        $this->user('Tom Tech', 'Technician');
        $this->user('Cara Customer', 'Customer', $this->org);
        $this->user('Carl Customer', 'Customer', $this->org);

        $staff = $this->get(route('admin.users'))->assertOk();
        $staff->assertSee('tom.tech@example.test')->assertSee($this->admin->email)->assertDontSee('cara.customer@example.test');
        $this->assertMatchesRegularExpression('/Staff <span class="dd-tab-count">2<\/span>/', $staff->getContent());
        $this->assertMatchesRegularExpression('/Clients <span class="dd-tab-count">2<\/span>/', $staff->getContent());

        $clients = $this->get(route('admin.users', ['tab' => 'clients']))->assertOk();
        $clients->assertSee('cara.customer@example.test')->assertSee('carl.customer@example.test')->assertSee('Acme Pty')->assertDontSee('tom.tech@example.test');
    }

    public function test_search_and_role_filter_work_within_a_tab(): void
    {
        $this->user('Tom Tech', 'Technician');
        $this->user('Tina Tech', 'Technician');
        $this->user('Cara Customer', 'Customer', $this->org);

        $this->get(route('admin.users', ['tab' => 'staff', 'q' => 'Tina']))->assertSee('tina.tech@example.test')->assertDontSee('tom.tech@example.test');
        $this->get(route('admin.users', ['tab' => 'staff', 'q' => 'Cara']))->assertDontSee('cara.customer@example.test');
        $this->get(route('admin.users', ['tab' => 'clients', 'q' => 'acme']))->assertSee('cara.customer@example.test');
        $this->get(route('admin.users', ['tab' => 'staff', 'role' => 'Administrator']))->assertSee($this->admin->email)->assertDontSee('tom.tech@example.test');
    }

    public function test_user_with_no_staff_role_counts_as_a_client(): void
    {
        $u = User::factory()->create(['name' => 'Roleless Rita', 'email' => 'roleless.rita@example.test']);

        $this->get(route('admin.users', ['tab' => 'clients']))->assertSee('roleless.rita@example.test');
        $this->get(route('admin.users'))->assertDontSee('roleless.rita@example.test');
        $this->assertNotNull($u);
    }

    // ---- create / edit rules --------------------------------------------------------------------------------

    public function test_create_form_asks_for_the_account_type_first(): void
    {
        $this->get(route('admin.users.create'))->assertOk()->assertSee('Account type')->assertSee('name="account_type"', false);
        $this->get(route('admin.users.create', ['type' => 'client']))->assertOk()->assertSee('value="client" data-account-type checked', false);
    }

    public function test_staff_cannot_be_created_with_organisations_or_a_customer_role(): void
    {
        $base = ['first_name' => 'S', 'last_name' => 'T', 'email' => 'st@example.test', 'mfa_preference' => 'enabled', 'account_type' => 'staff'];

        $this->post(route('admin.users.store'), $base + ['role' => 'Technician', 'client_ids' => [$this->org->id]])->assertSessionHasErrors('client_ids');
        $this->post(route('admin.users.store'), $base + ['role' => 'Customer'])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'st@example.test']);

        $this->post(route('admin.users.store'), $base + ['role' => 'Technician'])->assertSessionHasNoErrors();
        $this->assertTrue(User::where('email', 'st@example.test')->firstOrFail()->hasRole('Technician'));
    }

    public function test_client_needs_an_organisation_and_a_customer_class_role(): void
    {
        $base = ['first_name' => 'C', 'last_name' => 'U', 'email' => 'cu@example.test', 'mfa_preference' => 'enabled', 'account_type' => 'client'];

        $this->post(route('admin.users.store'), $base + ['role' => 'Customer'])->assertSessionHasErrors('client_ids');
        $this->post(route('admin.users.store'), $base + ['role' => 'Technician', 'client_ids' => [$this->org->id]])->assertSessionHasErrors('role');
        $this->post(route('admin.users.store'), $base + ['role' => 'Administrator', 'client_ids' => [$this->org->id]])->assertSessionHasErrors('role');
        $this->assertDatabaseMissing('users', ['email' => 'cu@example.test']);

        $this->post(route('admin.users.store'), $base + ['role' => 'Customer', 'client_ids' => [$this->org->id]])->assertSessionHasNoErrors();
        $u = User::where('email', 'cu@example.test')->firstOrFail();
        $this->assertSame([$this->org->id], $u->clients()->pluck('clients.id')->all());
    }

    public function test_account_type_is_required(): void
    {
        $this->post(route('admin.users.store'), ['first_name' => 'N', 'last_name' => 'T', 'email' => 'nt@example.test', 'role' => 'Technician', 'mfa_preference' => 'enabled'])
            ->assertSessionHasErrors('account_type');
    }

    public function test_edit_page_for_staff_shows_no_organisation_picker_values_and_for_clients_requires_one(): void
    {
        $tech = $this->user('Tom Tech', 'Technician');
        $page = $this->get(route('admin.users.edit', $tech))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="orgBlock"[^>]*hidden/', $page);

        $cust = $this->user('Cara Customer', 'Customer', $this->org);
        $page = $this->get(route('admin.users.edit', $cust))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="orgBlock"[^>]*hidden/', $page);
        $this->assertStringContainsString('Microsoft sign-in with their own Microsoft work account', $page);
        $this->assertStringContainsString('staff SAML connection', $page);

        $this->put(route('admin.users.update', $cust), $this->body($cust, ['account_type' => 'client', 'role' => 'Customer']))->assertSessionHasErrors('client_ids');
    }

    public function test_microsoft_and_password_fields_still_save(): void
    {
        $tech = $this->user('Tom Tech', 'Technician');

        $this->put(route('admin.users.update', $tech), $this->body($tech, ['sso_enabled' => '1', 'password_login_allowed' => '1']))->assertSessionHasNoErrors();

        $tech->refresh();
        $this->assertTrue((bool) $tech->sso_enabled);
        $this->assertTrue((bool) $tech->password_login_allowed);
    }

    // ---- changing type --------------------------------------------------------------------------------------

    public function test_changing_type_needs_confirmation_then_audits_and_revokes_sessions(): void
    {
        $tech = $this->user('Tom Tech', 'Technician');
        $tech->forceFill(['saml_object_id' => 'aaaaaaaa-0000-0000-0000-000000000001'])->save();
        DB::table('sessions')->insert(['id' => 'sess-1', 'user_id' => $tech->id, 'ip_address' => '127.0.0.1', 'user_agent' => 'x', 'payload' => 'x', 'last_activity' => time()]);

        $change = $this->body($tech, ['account_type' => 'client', 'role' => 'Customer', 'client_ids' => [$this->org->id]]);

        $this->put(route('admin.users.update', $tech), $change)->assertSessionHasErrors('confirm_type_change');
        $this->assertTrue($tech->fresh()->hasRole('Technician'));

        $this->flushSession();
        config(['session.driver' => 'database']); // SessionRevoker only acts on the database driver
        $this->put(route('admin.users.update', $tech), $change + ['confirm_type_change' => '1'])->assertSessionHasNoErrors();

        $tech->refresh();
        $this->assertTrue($tech->hasRole('Customer'));
        $this->assertSame([$this->org->id], $tech->clients()->pluck('clients.id')->all());
        $this->assertNull($tech->saml_object_id, 'the staff SAML link belonged to the old type');
        $this->assertSame(0, DB::table('sessions')->where('user_id', $tech->id)->count());
        $log = AuditLog::where('action', 'user.account_type.changed')->firstOrFail();
        $this->assertSame('client', $log->new_values['account_type']);
        $this->assertSame('staff', $log->old_values['account_type']);
    }

    public function test_client_to_staff_drops_organisations(): void
    {
        $cust = $this->user('Cara Customer', 'Customer', $this->org);

        $this->put(route('admin.users.update', $cust), $this->body($cust, ['account_type' => 'staff', 'role' => 'Technician', 'confirm_type_change' => '1']))->assertSessionHasNoErrors();

        $this->assertTrue($cust->fresh()->hasRole('Technician'));
        $this->assertSame(0, $cust->clients()->count());
    }

    public function test_only_administrators_may_change_the_type(): void
    {
        // The routes are Administrator-only already; the controller refuses on its own as defence in depth.
        $actor = User::factory()->create();
        $actor->assignRole('Technician');
        $cust = $this->user('Cara Customer', 'Customer', $this->org);

        $req = \Illuminate\Http\Request::create('/x', 'PUT', $this->body($cust, ['account_type' => 'staff', 'role' => 'Technician', 'confirm_type_change' => '1']));
        $req->setUserResolver(fn () => $actor);
        try {
            app(\App\Http\Controllers\Admin\UsersController::class)->update($req, $cust);
            $this->fail('expected a validation error');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('account_type', $e->errors());
        }
        $this->assertTrue($cust->fresh()->hasRole('Customer'));
    }

    // ---- stray links ---------------------------------------------------------------------------------------

    public function test_staff_with_organisations_see_a_notice_and_the_links_can_be_removed_with_audit(): void
    {
        $tech = $this->user('Tom Tech', 'Technician', $this->org);

        $this->get(route('admin.users.edit', $tech))->assertOk()
            ->assertSee('still has client organisation links')->assertSee('Remove organisation links');
        $this->get(route('admin.users'))->assertSee('Org links');

        // Saving the staff form does not silently delete them...
        $this->put(route('admin.users.update', $tech), $this->body($tech))->assertSessionHasNoErrors();
        $this->assertSame(1, $tech->clients()->count());

        // ...the explicit action does, and it is audited.
        $this->post(route('admin.users.client-links.remove', $tech))->assertRedirect();
        $this->assertSame(0, $tech->clients()->count());
        $log = AuditLog::where('action', 'user.client_links.removed')->firstOrFail();
        $this->assertSame('Acme Pty', $log->old_values['clients'][0]['name']);
        $this->get(route('admin.users.edit', $tech))->assertDontSee('still has client organisation links');
    }

    public function test_remove_links_is_administrator_only_and_refused_for_client_accounts(): void
    {
        $cust = $this->user('Cara Customer', 'Customer', $this->org);
        $this->post(route('admin.users.client-links.remove', $cust))->assertSessionHasErrors('client_ids');
        $this->assertSame(1, $cust->clients()->count());

        $tech = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $tech->assignRole('Technician');
        $staff = $this->user('Tom Tech', 'Technician', $this->org);
        $this->actingAs($tech)->post(route('admin.users.client-links.remove', $staff))->assertForbidden();
        $this->assertSame(1, $staff->clients()->count());
    }

    // ---- API ----------------------------------------------------------------------------------------------

    private function apiHeaders(array $scopes): array
    {
        $gen = \App\Models\ApiKey::generate();
        \App\Models\ApiKey::create([
            'user_id' => $this->admin->id, 'name' => 'k', 'key_prefix' => $gen['prefix'], 'key_hash' => $gen['hash'],
            'rate_limit_per_hour' => 1000, 'scopes' => $scopes, 'active' => true,
        ]);

        return ['x-api-key' => $gen['plain']];
    }

    public function test_api_user_create_follows_the_same_staff_and_client_rules(): void
    {
        $h = $this->apiHeaders(['users.write', 'users.admin']);
        $pw = FakeCredential::password();
        $p = fn (array $x) => $x + ['name' => 'New', 'email' => 'api@example.test', 'password' => $pw, 'password_confirmation' => $pw];

        $this->postJson('/api/v1/users', $p(['role' => 'Technician', 'client_ids' => [$this->org->id]]), $h)->assertStatus(422)->assertJsonValidationErrors('client_ids');
        $this->postJson('/api/v1/users', $p(['role' => 'Customer']), $h)->assertStatus(422)->assertJsonValidationErrors('client_ids');
        $this->assertDatabaseMissing('users', ['email' => 'api@example.test']);

        $this->postJson('/api/v1/users', $p(['role' => 'Customer', 'client_ids' => [$this->org->id]]), $h)->assertCreated();
        $this->assertSame(1, User::where('email', 'api@example.test')->firstOrFail()->clients()->count());
        $this->postJson('/api/v1/users', $p(['email' => 'api2@example.test', 'role' => 'Technician']), $h)->assertCreated();
    }
}
