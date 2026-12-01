<?php

namespace Tests\Feature\Sso;

use App\Models\PlatformCertificate;
use App\Models\SamlConnection;
use App\Models\User;
use App\Services\Https\PlatformHttps;
use App\Services\Microsoft\MicrosoftSettings;
use App\Support\Security\UrlHardening;
use Illuminate\Support\Facades\Cache;

/** SSO addresses (SAML Entity ID / Reply URL, Microsoft redirect URI) must be https once HTTPS is configured. */
class SsoHttpsUrlsTest extends SsoTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'http://dash.example.com']);
        Cache::flush();
    }

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    private function activeCertificate(bool $expired = false): PlatformCertificate
    {
        return PlatformCertificate::create([
            'hostname' => 'dash.example.com', 'source' => 'upload', 'is_active' => true,
            'not_before' => now()->subDay(), 'not_after' => $expired ? now()->subDay() : now()->addDays(60),
        ]);
    }

    public function test_urls_stay_http_when_https_is_not_configured(): void
    {
        UrlHardening::apply();

        $this->assertFalse(UrlHardening::platformHttpsConfigured());
        $this->assertSame('http://dash.example.com/saml/x/acs', url('/saml/x/acs'));
        $this->assertFalse(UrlHardening::generatedUrlsAreHttps());
    }

    public function test_force_https_upgrades_every_sso_address(): void
    {
        PlatformHttps::setForce(true);
        UrlHardening::apply();

        $c = $this->staffConnection();
        $this->assertStringStartsWith('https://dash.example.com/', $c->acsUrl());
        $this->assertStringStartsWith('https://dash.example.com/', $c->spEntityId());
        $this->assertStringStartsWith('https://dash.example.com/', MicrosoftSettings::redirectUri());
        $this->assertStringStartsWith('https://dash.example.com/', SamlConnection::acsUrlFor((string) \Illuminate\Support\Str::uuid()));
    }

    public function test_an_active_certificate_upgrades_addresses_but_an_expired_one_does_not(): void
    {
        $cert = $this->activeCertificate(expired: true);
        $this->assertFalse(UrlHardening::platformHttpsConfigured());

        $cert->update(['not_after' => now()->addDays(30)]); // saving clears the cached answer
        $this->assertTrue(UrlHardening::platformHttpsConfigured());

        UrlHardening::apply();
        $this->assertSame('https://dash.example.com/auth/microsoft/callback', MicrosoftSettings::redirectUri());
    }

    public function test_https_app_url_is_kept_and_port_and_path_survive_upgrade(): void
    {
        config(['app.url' => 'http://dash.example.com:8443/portal']);
        PlatformHttps::setForce(true);

        $this->assertSame('https://dash.example.com:8443/portal', UrlHardening::rootUrl());

        config(['app.url' => 'https://dash.example.com']);
        PlatformHttps::setForce(false);
        $this->assertSame('https://dash.example.com', UrlHardening::rootUrl());
    }

    public function test_sso_pages_warn_when_addresses_are_http_and_not_when_https(): void
    {
        $admin = $this->admin();
        UrlHardening::apply();

        $this->actingAs($admin)->get(route('admin.sso.create'))->assertOk()->assertSee('These sign-in addresses use http, not https');
        $this->actingAs($admin)->get(route('admin.sso.index'))->assertOk()->assertSee('These sign-in addresses use http, not https');

        PlatformHttps::setForce(true);
        UrlHardening::apply();

        $this->actingAs($admin)->get(route('admin.sso.create'))->assertOk()
            ->assertDontSee('These sign-in addresses use http, not https')
            ->assertSee('https://dash.example.com/saml/', false);
    }
}
