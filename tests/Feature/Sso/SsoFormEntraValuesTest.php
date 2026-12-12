<?php

namespace Tests\Feature\Sso;

use App\Models\SamlConnection;
use App\Models\User;
use App\Services\Saml\CertificateInfo;
use Tests\Support\SamlFixture;

/** Staff SSO form: Entra values on create, pre-generated connection UUID, certificate information, escaping. */
class SsoFormEntraValuesTest extends SsoTestCase
{
    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'name' => 'Contoso staff', 'entra_tenant_id' => SamlFixture::TENANT,
            'idp_entity_id' => 'https://sts.windows.net/'.SamlFixture::TENANT.'/',
            'idp_sso_url' => 'https://login.microsoftonline.com/'.SamlFixture::TENANT.'/saml2',
            'idp_x509_cert' => $this->idpKey['cert'], 'domains' => 'contoso.com',
            'group_role_map' => '11111111-1111-1111-1111-111111111111 = Technician',
        ];
    }

    /** Self-signed cert valid for $days, generated here with ext-openssl. */
    private function cert(int $days, string $cn = 'Entra test'): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $csr = openssl_csr_new(['commonName' => $cn], $key, ['digest_alg' => 'sha256']);
        $x509 = openssl_csr_sign($csr, null, $key, $days, ['digest_alg' => 'sha256']);
        openssl_x509_export($x509, $pem);

        return preg_replace('/\s+/', '', str_replace(['-----BEGIN CERTIFICATE-----', '-----END CERTIFICATE-----'], '', $pem));
    }

    public function test_create_form_shows_entra_values_with_the_pregenerated_uuid_and_copy_buttons(): void
    {
        $page = $this->actingAs($this->admin())->get(route('admin.sso.create'))->assertOk();

        $uuid = session('sso_pending_connection_uuid');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid);

        $page->assertSee('Values for Microsoft Entra')
            ->assertSee('Identifier (Entity ID)')
            ->assertSee('Reply URL (Assertion Consumer Service URL)')
            ->assertSee('Sign on URL (Optional)')
            ->assertSee('Relay State (Optional)')
            ->assertSee('leave blank')
            ->assertSee(url('/saml/'.$uuid.'/metadata'), false)
            ->assertSee(url('/saml/'.$uuid.'/acs'), false)
            ->assertSee(url('/saml/'.$uuid.'/login'), false)
            ->assertSee('name="connection_uuid" value="'.$uuid.'"', false)
            ->assertSee('data-copy-for="sso-v-acs"', false)
            ->assertSee('navigator.clipboard', false)
            ->assertSee('Setup guide')
            ->assertSee(route('help.show', ['security', 'staff-sso-saml']), false)
            ->assertSee('Steps in Microsoft Entra')
            ->assertSee('Certificate (Base64)')
            ->assertSee('Login URL (Identity Provider Single Sign-On URL)')
            ->assertSee('Microsoft Entra Identifier (Identity Provider Issuer)');

        // Reload keeps the same reserved values (the admin may already have pasted them into Entra).
        $this->get(route('admin.sso.create'))->assertSee(url('/saml/'.$uuid.'/acs'), false);
    }

    public function test_page_sections_are_in_the_documented_order(): void
    {
        $html = $this->actingAs($this->admin())->get(route('admin.sso.create'))->getContent();

        $positions = array_map(fn ($t) => strpos($html, $t), ['Values for Microsoft Entra', 'Values from Microsoft Entra', 'Group to role mapping', 'Connection options']);
        $this->assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        $this->assertSame($sorted, $positions);
    }

    public function test_saving_uses_the_pregenerated_uuid(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('admin.sso.create'));
        $uuid = session('sso_pending_connection_uuid');

        $this->post(route('admin.sso.store'), $this->payload(['connection_uuid' => $uuid]))->assertSessionHasNoErrors();

        $c = SamlConnection::firstOrFail();
        $this->assertSame($uuid, $c->uuid);
        $this->assertNull(session('sso_pending_connection_uuid'), 'the reservation is consumed');

        $this->get(route('admin.sso.edit', $c))->assertOk()->assertSee(url('/saml/'.$uuid.'/acs'), false)->assertSee('Values for Microsoft Entra');
    }

    public function test_failed_validation_keeps_the_same_uuid(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('admin.sso.create'));
        $uuid = session('sso_pending_connection_uuid');

        $this->post(route('admin.sso.store'), $this->payload(['connection_uuid' => $uuid, 'name' => '']))->assertSessionHasErrors('name');
        $this->get(route('admin.sso.create'))->assertSee(url('/saml/'.$uuid.'/acs'), false);
    }

    public function test_forged_missing_malformed_and_duplicate_uuids_are_rejected(): void
    {
        $this->actingAs($this->admin());
        $this->get(route('admin.sso.create'));
        $existing = $this->staffConnection(['name' => 'Other'], ['other.org']);

        foreach ([
            'well-formed but not reserved by this session' => '5b3f2c1e-8d4a-4f6b-9c7d-1a2b3c4d5e6f',
            'missing' => '',
            'not a uuid' => 'not-a-uuid',
            'v1 uuid' => '6ba7b810-9dad-11d1-80b4-00c04fd430c8',
            'uuid of another connection' => $existing->uuid,
        ] as $why => $forged) {
            $this->get(route('admin.sso.create'));
            $this->post(route('admin.sso.store'), $this->payload(['connection_uuid' => $forged]))->assertSessionHasErrors('connection_uuid');
            $this->assertSame(1, SamlConnection::count(), $why);
        }

        // Session already holding a pending UUID that later got used elsewhere: duplicate is refused too.
        $this->get(route('admin.sso.create'));
        $reserved = session('sso_pending_connection_uuid');
        (new SamlConnection())->forceFill(['uuid' => $reserved] + collect($this->payload(['domains' => 'x.org']))->only(['name', 'entra_tenant_id', 'idp_entity_id', 'idp_sso_url', 'idp_x509_cert'])->all())->save();
        $this->post(route('admin.sso.store'), $this->payload(['connection_uuid' => $reserved]))->assertSessionHasErrors('connection_uuid');
    }

    public function test_a_forged_uuid_cannot_overwrite_or_hijack_an_existing_connection(): void
    {
        $this->actingAs($this->admin());
        $victim = $this->staffConnection(['name' => 'Victim'], ['victim.org']);
        $this->get(route('admin.sso.create'));

        $this->post(route('admin.sso.store'), $this->payload(['connection_uuid' => $victim->uuid]))->assertSessionHasErrors('connection_uuid');

        $this->assertSame('Victim', $victim->fresh()->name);
        $this->assertSame(1, SamlConnection::count());
    }

    public function test_no_double_escaped_entities_on_the_sso_form(): void
    {
        $admin = $this->actingAs($this->admin());
        $create = $admin->get(route('admin.sso.create'))->assertOk();
        $c = $this->staffConnection();
        $edit = $this->get(route('admin.sso.edit', $c))->assertOk();

        foreach ([$create->getContent(), $edit->getContent()] as $html) {
            foreach (['&amp;quot;', '&amp;amp;', '&amp;#039;', '&amp;lt;', '&amp;gt;'] as $bad) {
                $this->assertStringNotContainsString($bad, $html);
            }
            $this->assertStringContainsString('“Staff sign-in”', $html);
        }
    }

    public function test_certificate_information_is_parsed_from_the_certificate(): void
    {
        $cert = $this->cert(400, 'Microsoft Azure Federated SSO Certificate');
        $c = $this->staffConnection(['idp_x509_cert' => $cert]);

        $info = CertificateInfo::describe($cert);
        $this->assertStringContainsString('Microsoft Azure Federated SSO Certificate', $info['subject']);
        $this->assertSame(hash('sha1', base64_decode($cert)), strtolower(str_replace(':', '', $info['sha1'])));
        $this->assertSame(hash('sha256', base64_decode($cert)), strtolower(str_replace(':', '', $info['sha256'])));
        $this->assertStringContainsStringIgnoringCase('sha256', $info['algorithm']);
        $this->assertFalse($info['expiring']);

        $this->actingAs($this->admin())->get(route('admin.sso.edit', $c))->assertOk()
            ->assertSee('Certificate information')
            ->assertSee('Microsoft Azure Federated SSO Certificate')
            ->assertSee($info['sha1'])
            ->assertSee($info['sha256'])
            ->assertSee($info['serial'])
            ->assertSee('SHA-1 thumbprint')
            ->assertSee('SHA-256 thumbprint')
            ->assertSee('Signature algorithm')
            ->assertSee('Valid from')
            ->assertSee('Valid to')
            ->assertDontSee('Expires in');
    }

    public function test_expiry_warning_within_sixty_days_and_expired_state(): void
    {
        $soon = $this->cert(20);
        $c = $this->staffConnection(['idp_x509_cert' => $soon, 'idp_x509_cert_2' => $this->cert(400, 'Rollover cert')]);

        $this->actingAs($this->admin())->get(route('admin.sso.edit', $c))->assertOk()
            ->assertSee('Expires in 19 days')
            ->assertSee('Rollover cert')
            ->assertSee('Valid, 399 days left');

        $this->assertTrue(CertificateInfo::describe($soon)['expiring']);

        $this->travel(30)->days();
        $info = CertificateInfo::describe($soon);
        $this->assertTrue($info['expired']);
        $this->assertFalse($info['expiring']);
        $this->flushSession(); // 30 days later: a new browser session (the idle timeout would end the old one)
        $this->actingAs($this->admin())->get(route('admin.sso.edit', $c))->assertSee('Expired');
    }

    public function test_certificate_preview_endpoint_describes_pem_and_rejects_garbage(): void
    {
        $cert = $this->cert(300, 'Preview cert');
        $pem = "-----BEGIN CERTIFICATE-----\n".chunk_split($cert, 64, "\n")."-----END CERTIFICATE-----";
        $this->actingAs($this->admin());

        $this->postJson(route('admin.sso.certificate-info'), ['cert' => $pem])->assertOk()->assertJson(['ok' => true])->assertJsonPath('html', fn ($h) => str_contains($h, 'Preview cert'));
        $this->postJson(route('admin.sso.certificate-info'), ['cert' => 'garbage'])->assertOk()->assertJson(['ok' => false]);
        $this->postJson(route('admin.sso.certificate-info'), ['cert' => str_repeat('A', 30000)])->assertStatus(422);
    }

    public function test_certificate_preview_is_administrator_only(): void
    {
        $tech = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $tech->assignRole('Technician');

        $this->actingAs($tech)->postJson(route('admin.sso.certificate-info'), ['cert' => 'x'])->assertForbidden();
    }

    public function test_setup_guide_link_opens_the_staff_sso_help_article_for_administrators(): void
    {
        $this->actingAs($this->admin())->get(route('help.show', ['security', 'staff-sso-saml']))
            ->assertOk()->assertSee('Values for Microsoft Entra');
    }
}
