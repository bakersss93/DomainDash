<?php

namespace Tests\Feature\Sso;

use App\Models\Client;
use App\Models\SamlConnection;
use App\Models\SamlLoginDiagnostic;
use App\Models\User;
use App\Services\Saml\SamlDiagnostics;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SamlFixture;

class SamlDiagnosticsTest extends SsoTestCase
{
    private const GROUP = 'aaaaaaaa-1111-1111-1111-111111111111';
    private const ROLE_CLAIM = 'http://schemas.microsoft.com/ws/2008/06/identity/claims/role';
    private const OVERAGE = 'http://schemas.microsoft.com/claims/groups.link';

    private function mapped(array $attrs = []): SamlConnection
    {
        return $this->staffConnection($attrs + ['group_role_map' => [['group_id' => self::GROUP, 'role' => 'Technician']]]);
    }

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function last(SamlConnection $c): SamlLoginDiagnostic
    {
        return SamlLoginDiagnostic::query()->where('saml_connection_id', $c->id)->latest('id')->firstOrFail();
    }

    private function attemptsPage(SamlConnection $c): string
    {
        auth()->logout();
        $this->flushSession();

        return $this->actingAs($this->admin())->get(route('admin.sso.edit', $c))->assertOk()->getContent();
    }

    // ---- recorded outcomes --------------------------------------------------------------------------------

    public function test_missing_groups_claim_is_recorded_with_the_entra_hint(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect(route('login'));

        $d = $this->last($c);
        $this->assertSame('failure', $d->outcome);
        $this->assertSame('no_group_match', $d->reason);
        $this->assertFalse($d->groups_claim_present);
        $this->assertSame('alice@contoso.com', $d->email);
        $this->assertSame('alice@contoso.com', $d->name_id);
        $this->assertSame(SamlFixture::TENANT, $d->tenant_id);
        $this->assertSame([], $d->groups);

        $page = $this->attemptsPage($c);
        $this->assertStringContainsString('Last sign-in attempts', $page);
        $this->assertStringContainsString('Add a group claim in Entra: Attributes &amp; Claims &gt; Add a group claim &gt; Security groups &gt; Source attribute: Group ID', $page);
    }

    public function test_group_names_instead_of_guids_are_detected(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['groups' => ['DomainDash Admins']])->assertRedirect(route('login'));

        $d = $this->last($c);
        $this->assertTrue($d->groups_claim_present);
        $this->assertTrue($d->groups_look_like_names);
        $this->assertSame(['DomainDash Admins'], $d->groups);

        $page = $this->attemptsPage($c);
        $this->assertStringContainsString('Entra is sending group names', $page);
        $this->assertStringContainsString('change the source attribute to Group ID', $page);
    }

    public function test_unmatched_guids_are_shown_so_the_admin_can_copy_them(): void
    {
        $c = $this->mapped();
        $other = 'bbbbbbbb-2222-2222-2222-222222222222';
        $this->ssoLogin($c, ['groups' => [$other]])->assertRedirect(route('login'));

        $d = $this->last($c);
        $this->assertSame('no_group_match', $d->reason);
        $this->assertFalse($d->groups_look_like_names);
        $this->assertSame([$other], $d->groups);

        $page = $this->attemptsPage($c);
        $this->assertStringContainsString($other, $page);
        $this->assertStringContainsString('none match a mapping line', $page);
        $this->assertStringContainsString('0 of 1 received group value(s)', $page);
    }

    public function test_groups_overage_is_recorded(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['extraAttributes' => [self::OVERAGE => ['https://graph.microsoft.com/v1.0/users/x/getMemberObjects']]])->assertRedirect(route('login'));

        $d = $this->last($c);
        $this->assertSame('groups_overage', $d->reason);
        $this->assertTrue($d->groups_overage);
        $this->assertStringContainsString('assign the groups to the application', $this->attemptsPage($c));
    }

    public function test_success_records_groups_roles_and_highlights_the_matching_group(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['groups' => [self::GROUP, 'cccccccc-3333-3333-3333-333333333333']])->assertRedirect();
        $this->assertAuthenticated();

        $d = $this->last($c);
        $this->assertSame('success', $d->outcome);
        $this->assertSame(['Technician'], $d->roles);
        $this->assertCount(2, $d->groups);

        $page = $this->attemptsPage($c);
        $this->assertMatchesRegularExpression('/sso-group\s+sso-group--match[^>]*>[^<]*'.self::GROUP.'/', $page);
        $this->assertStringContainsString('1 of 2 received group value(s) match', $page);
    }

    public function test_user_message_points_to_the_admin_page_without_internals(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['groups' => ['bbbbbbbb-2222-2222-2222-222222222222']]);

        $msg = session('errors')->first('email');
        $this->assertStringContainsString("Ask your administrator to check the connection's Last sign-in attempts", $msg);
        $this->assertStringNotContainsString('bbbbbbbb', $msg);
    }

    public function test_the_raw_assertion_and_signature_are_never_stored(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['groups' => [self::GROUP]]);

        $this->assertEqualsCanonicalizing(
            ['id', 'saml_connection_id', 'occurred_at', 'outcome', 'reason', 'email', 'name_id', 'tenant_id', 'groups_claim_present', 'groups_claim_source', 'groups', 'groups_look_like_names', 'groups_overage', 'roles', 'authn_instant', 'created_at', 'updated_at'],
            Schema::getColumnListing('saml_login_diagnostics')
        );
        $dump = json_encode(SamlLoginDiagnostic::query()->get()->toArray());
        foreach (['SignatureValue', 'X509Certificate', 'saml:Assertion', 'DigestValue', $this->idpKey['cert']] as $needle) {
            $this->assertStringNotContainsString($needle, $dump);
        }
    }

    public function test_only_the_last_twenty_attempts_are_kept_per_connection(): void
    {
        $c = $this->mapped();
        $other = $this->staffConnection(['name' => 'Other'], ['fabrikam.com']);
        $svc = app(SamlDiagnostics::class);

        for ($i = 1; $i <= 25; $i++) {
            $svc->record($c, 'failure', 'no_group_match', null, null, "u{$i}@contoso.com");
        }
        $svc->record($other, 'failure', 'no_group_match', null, null, 'o@fabrikam.com');

        $kept = SamlLoginDiagnostic::query()->where('saml_connection_id', $c->id)->orderBy('id')->pluck('email');
        $this->assertCount(20, $kept);
        $this->assertSame('u6@contoso.com', $kept->first());
        $this->assertSame('u25@contoso.com', $kept->last());
        $this->assertSame(1, SamlLoginDiagnostic::query()->where('saml_connection_id', $other->id)->count(), 'other connections are untouched');
    }

    public function test_the_card_is_administrator_only(): void
    {
        $c = $this->mapped();
        $tech = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $tech->assignRole('Technician');

        $this->actingAs($tech)->get(route('admin.sso.edit', $c))->assertForbidden();
    }

    // ---- claim names, GUID normalisation --------------------------------------------------------------------

    public function test_role_claim_variant_maps_like_the_groups_claim(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['extraAttributes' => [self::ROLE_CLAIM => [self::GROUP]]])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertTrue(User::where('email', 'alice@contoso.com')->firstOrFail()->hasRole('Technician'));
        $d = $this->last($c);
        $this->assertSame('role', $d->groups_claim_source);
        $this->assertSame([self::GROUP], $d->groups);
    }

    public function test_default_entra_group_claim_name_is_read(): void
    {
        $this->assertSame('http://schemas.microsoft.com/ws/2008/06/identity/claims/groups', config('saml.claims.groups'));
        $this->assertSame(self::ROLE_CLAIM, config('saml.claims.roles'));
    }

    public function test_received_ids_with_upper_case_braces_and_spaces_still_match(): void
    {
        $c = $this->mapped();
        $this->ssoLogin($c, ['groups' => ['  {'.strtoupper(self::GROUP).'} ']])->assertRedirect();

        $this->assertAuthenticated();
        $this->assertTrue(User::where('email', 'alice@contoso.com')->firstOrFail()->hasRole('Technician'));
    }

    public function test_a_legacy_unnormalised_mapping_row_still_matches_at_login(): void
    {
        $c = $this->mapped();
        $c->forceFill(['group_role_map' => [['group_id' => ' {'.strtoupper(self::GROUP).'} ', 'role' => 'Technician']]])->save();

        $this->ssoLogin($c, ['groups' => [self::GROUP]])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_pasted_mapping_ids_are_normalised_on_save(): void
    {
        $this->actingAs($this->admin());
        $c = $this->mapped();
        $messy = " {".strtoupper(self::GROUP)."} \n  ".strtoupper('bbbbbbbb-2222-2222-2222-222222222222');

        $this->put(route('admin.sso.update', $c), [
            'name' => 'Contoso staff', 'entra_tenant_id' => SamlFixture::TENANT,
            'idp_entity_id' => $c->idp_entity_id, 'idp_sso_url' => $c->idp_sso_url, 'idp_x509_cert' => $this->idpKey['cert'],
            'domains' => 'contoso.com', 'enabled' => '1', 'group_map' => ['Technician' => $messy],
        ])->assertSessionHasNoErrors();

        $map = collect($c->fresh()->group_role_map)->pluck('group_id')->all();
        $this->assertSame([self::GROUP, 'bbbbbbbb-2222-2222-2222-222222222222'], $map);

        // The text-line format normalises too.
        [$rows] = app(\App\Services\Saml\ConnectionValidator::class)->parseGroupMap(' {'.strtoupper(self::GROUP).'}  =  Technician');
        $this->assertSame([['group_id' => self::GROUP, 'role' => 'Technician']], $rows);
    }

    // ---- ForceAuthn ------------------------------------------------------------------------------------------

    private function authnRequestXml(SamlConnection $c): string
    {
        $location = $this->get($c->loginUrl())->assertRedirect()->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $q);

        return (string) gzinflate(base64_decode($q['SAMLRequest']));
    }

    public function test_force_authn_is_off_by_default_and_set_when_enabled(): void
    {
        // With the re-authentication window off (0 = never) only the connection's own switch decides.
        \App\Models\Setting::put('sso', ['staff_reauth_hours' => 0, 'client_reauth_hours' => 0]);
        $c = $this->mapped();
        $this->assertStringNotContainsString('ForceAuthn', $this->authnRequestXml($c));

        $c->update(['force_authn' => true]);
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($c->fresh()));
    }

    public function test_force_authn_can_be_saved_from_the_connection_form(): void
    {
        $this->actingAs($this->admin());
        $c = $this->mapped();
        $payload = [
            'name' => 'Contoso staff', 'entra_tenant_id' => SamlFixture::TENANT, 'idp_entity_id' => $c->idp_entity_id,
            'idp_sso_url' => $c->idp_sso_url, 'idp_x509_cert' => $this->idpKey['cert'], 'domains' => 'contoso.com',
            'enabled' => '1', 'group_map' => ['Technician' => self::GROUP],
        ];

        $this->put(route('admin.sso.update', $c), $payload + ['force_authn' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($c->fresh()->force_authn);
        $this->get(route('admin.sso.edit', $c))->assertSee('Always ask for Microsoft sign-in');
        $this->put(route('admin.sso.update', $c), $payload + ['force_authn' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($c->fresh()->force_authn);
    }

    // ---- staff role beats a stray client link ----------------------------------------------------------------

    public function test_staff_role_user_with_a_stray_client_link_may_use_staff_saml(): void
    {
        $c = $this->mapped();
        $u = User::factory()->create(['email' => 'alice@contoso.com', 'sso_enabled' => true]);
        $u->assignRole('Administrator');
        $u->clients()->attach(Client::create(['business_name' => 'Stray'])->id);

        $this->ssoLogin($c, ['groups' => [self::GROUP]])->assertRedirect();

        $this->assertAuthenticatedAs($u->fresh());
        $this->assertSame(1, $u->clients()->count(), 'sign-in does not touch the link');
    }

    public function test_customer_user_with_a_client_is_still_refused(): void
    {
        $c = $this->mapped();
        $u = User::factory()->create(['email' => 'alice@contoso.com', 'sso_enabled' => true]);
        $u->assignRole('Customer');
        $u->clients()->attach(Client::create(['business_name' => 'Acme'])->id);

        $this->ssoLogin($c, ['groups' => [self::GROUP]])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertSame('client_user_on_staff_connection', $this->last($c)->reason);
        $this->assertFalse($u->fresh()->hasRole('Technician'));
    }

    public function test_customer_class_role_without_a_client_is_refused_and_jit_never_attaches_clients(): void
    {
        $c = $this->mapped();
        $u = User::factory()->create(['email' => 'alice@contoso.com', 'sso_enabled' => true]);
        $u->assignRole('Customer');
        $this->ssoLogin($c, ['groups' => [self::GROUP]])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->ssoLogin($c, ['email' => 'newbie@contoso.com', 'objectId' => 'aaaaaaaa-0000-0000-0000-000000000009', 'groups' => [self::GROUP]])->assertRedirect();
        $new = User::where('email', 'newbie@contoso.com')->firstOrFail();
        $this->assertSame(0, $new->clients()->count());
    }
}
