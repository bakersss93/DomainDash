<?php

namespace Tests\Feature\Sso;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Auth\ReauthPolicy;
use Illuminate\Support\Facades\DB;
use Tests\Support\SamlFixture;

/** Staff Microsoft (SAML) re-authentication policy: ForceAuthn, AuthnInstant check, session expiry, remember-me. */
class SsoReauthenticationTest extends SsoTestCase
{
    private string $pw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pw = \Tests\Support\FakeCredential::password();
        $this->relaxSessionTimeouts();
    }

    /** These tests are about the Microsoft window: take the (shorter) generic idle timeout and maximum length out of the way. */
    private function relaxSessionTimeouts(): void
    {
        $d = ['idle_minutes' => 1440, 'max_hours' => 0, 'remember_enabled' => true, 'remember_days' => 90];
        Setting::put(\App\Services\Auth\SessionPolicy::KEY, ['staff' => $d, 'client' => $d]);
    }

    private function window(int $staff, int $client = 24): void
    {
        Setting::put('sso', ['staff_login' => 'both', 'client_login' => 'both', 'staff_reauth_hours' => $staff, 'client_reauth_hours' => $client]);
    }

    private function authnRequestXml($response): string
    {
        parse_str((string) parse_url($response->headers->get('Location'), PHP_URL_QUERY), $q);

        return (string) gzinflate(base64_decode($q['SAMLRequest']));
    }

    private function staffUser(string $email = 'alice@contoso.com', array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['email' => $email, 'sso_enabled' => true]);
        $u->assignRole('Technician');

        return $u;
    }

    // ---- ForceAuthn at login start ---------------------------------------------------------------------------------

    public function test_force_authn_is_sent_for_a_first_time_user_and_for_unknown_emails(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);
        $this->staffUser();

        $this->withSession(['login.email' => 'alice@contoso.com']);
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));

        $this->flushSession();
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));
    }

    public function test_force_authn_is_sent_when_the_last_microsoft_sign_in_is_stale_but_not_when_fresh(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);
        $u = $this->staffUser();

        $u->forceFill(['sso_authenticated_at' => now()->subHours(2)])->save();
        $this->withSession(['login.email' => 'alice@contoso.com']);
        $this->assertStringNotContainsString('ForceAuthn', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));

        $u->forceFill(['sso_authenticated_at' => now()->subHours(13)])->save();
        $this->withSession(['login.email' => 'alice@contoso.com']);
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));
    }

    public function test_the_connection_always_ask_switch_overrides_a_fresh_sign_in(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician', 'force_authn' => true]);
        $this->staffUser(attrs: ['sso_authenticated_at' => now()->subMinutes(5)]);

        $this->withSession(['login.email' => 'alice@contoso.com']);
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));
    }

    public function test_window_zero_keeps_the_old_behaviour(): void
    {
        $this->window(0);
        $c = $this->staffConnection(['default_role' => 'Technician']);
        $this->staffUser(attrs: ['sso_authenticated_at' => now()->subYears(2)]);

        $this->withSession(['login.email' => 'alice@contoso.com']);
        $this->assertStringNotContainsString('ForceAuthn', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));

        // ... and an ancient AuthnInstant is accepted, the session never expires.
        $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => -86400 * 30])->assertRedirect();
        $this->assertAuthenticated();
        $this->travel(10)->days();
        $this->app['auth']->forgetGuards();
        $this->withSession([\App\Services\Auth\SessionPolicy::LAST_ACTIVITY_AT => now()->getTimestamp(), \App\Services\Auth\SessionPolicy::LOGIN_AT => now()->getTimestamp()]);
        $this->get('/dashboard')->assertSuccessful();
    }

    // ---- ACS: AuthnInstant -----------------------------------------------------------------------------------------

    public function test_acs_accepts_a_fresh_authn_instant_and_records_it(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);

        $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => -3600])->assertRedirect();

        $this->assertAuthenticated();
        $u = User::where('email', 'alice@contoso.com')->firstOrFail();
        $this->assertEqualsWithDelta(time() - 3600, $u->sso_authenticated_at->getTimestamp(), 5);
        $this->assertEqualsWithDelta(time() - 3600, session('auth.sso_at'), 5);
        $this->assertEqualsWithDelta(time() - 3600, \App\Models\SamlLoginDiagnostic::latest('id')->first()->authn_instant->getTimestamp(), 5);
    }

    public function test_acs_rejects_a_stale_authn_instant_with_diagnostics_and_audit(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);

        $res = $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => -13 * 3600]);

        $res->assertRedirect(route('login'));
        $res->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->assertNull(User::where('email', 'alice@contoso.com')->first(), 'no account is created for a refused sign-in');
        $d = \App\Models\SamlLoginDiagnostic::latest('id')->firstOrFail();
        $this->assertSame('reauth_stale', $d->reason);
        $this->assertEqualsWithDelta(time() - 13 * 3600, $d->authn_instant->getTimestamp(), 5);
        $this->assertSame(1, AuditLog::where('action', 'sso.login.failed')->get()->filter(fn ($l) => ($l->context['reason'] ?? null) === 'reauth_stale')->count());
        // The next attempt must make Microsoft prompt.
        $this->assertTrue((bool) session(ReauthPolicy::FORCE_FLAG));
        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));
        $this->assertNull(session(ReauthPolicy::FORCE_FLAG));
    }

    public function test_the_login_page_explains_a_required_re_authentication_only_in_the_sso_views(): void
    {
        $this->staffConnection(['default_role' => 'Technician']);
        $this->staffUser();

        $this->withSession(['login.email' => 'alice@contoso.com', ReauthPolicy::FORCE_FLAG => true])->get(route('login'))
            ->assertOk()->assertSee('Your session expired, sign in with Microsoft again.');
        $this->flushSession();
        $this->get(route('login'))->assertOk()->assertDontSee('Your session expired');
    }

    public function test_acs_rejects_an_authn_instant_in_the_future_but_allows_skew(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);

        $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => 3600])->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame('reauth_stale', \App\Models\SamlLoginDiagnostic::latest('id')->first()->reason);

        $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => 20])->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_acs_boundary_is_the_window_plus_skew(): void
    {
        $this->window(2);
        $c = $this->staffConnection(['default_role' => 'Technician']);

        $this->ssoLogin($c, ['email' => 'alice@contoso.com', 'authnInstant' => -(2 * 3600 + 30)])->assertRedirect();
        $this->assertAuthenticated();
    }

    // ---- session freshness -----------------------------------------------------------------------------------------

    private function loggedIn(): User
    {
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect();
        $this->assertAuthenticated();

        return User::where('email', 'alice@contoso.com')->firstOrFail();
    }

    private function dash(string $uri = '/dashboard', array $headers = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers)->get($uri);
    }

    public function test_the_session_ends_after_the_window_and_the_login_page_asks_for_microsoft_again(): void
    {
        $this->loggedIn();
        $this->travel(11)->hours();
        $this->dash()->assertSuccessful();

        $this->travel(2)->hours();
        $this->dash()->assertRedirect(route('login'))->assertSessionHas('status', ReauthPolicy::MESSAGE);
        $this->assertGuest();
        $this->assertSame('alice@contoso.com', session('login.email'));

        $page = $this->get(route('login'));
        $page->assertOk()->assertSee('For security, please sign in with Microsoft again.')->assertSee('value="alice@contoso.com"', false);
        $this->assertTrue((bool) session(ReauthPolicy::FORCE_FLAG));
    }

    public function test_json_requests_get_a_401_when_the_session_is_too_old(): void
    {
        $this->loggedIn();
        $this->travel(13)->hours();

        $this->dash('/dashboard', ['Accept' => 'application/json'])->assertStatus(401)->assertJson(['message' => ReauthPolicy::MESSAGE]);
        $this->assertGuest();
    }

    public function test_a_changed_window_applies_to_existing_sessions_and_a_session_without_a_timestamp_is_refused(): void
    {
        $this->loggedIn();
        $this->window(1);
        $this->travel(2)->hours();
        $this->dash()->assertRedirect(route('login'));
        $this->travelBack();

        $this->window(12);
        $this->ssoLogin(\App\Models\SamlConnection::firstOrFail(), ['email' => 'alice@contoso.com'])->assertRedirect();
        $this->dash()->assertSuccessful();
        $this->withSession(['auth.sso_at' => null]);
        $this->dash()->assertRedirect(route('login'));
    }

    public function test_the_next_login_after_expiry_sends_force_authn_and_a_fresh_one_resets_the_clock(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect();
        $this->travel(13)->hours();
        $this->dash()->assertRedirect(route('login'));
        $this->travelBack();

        $this->assertStringContainsString('ForceAuthn="true"', $this->authnRequestXml($this->get($c->loginUrl())->assertRedirect()));
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect();
        $this->dash()->assertSuccessful();
    }

    // ---- remember me -----------------------------------------------------------------------------------------------

    /** Sign in with a password + "keep me logged in", then come back with only the cookie (no session). */
    private function rememberedVisit(User $user, string $uri = '/dashboard')
    {
        $this->post('/login', ['email' => $user->email, 'password' => $this->pw, 'remember' => '1'])->assertRedirect();
        $this->assertAuthenticated();
        $cookie = collect($this->app['cookie']->getQueuedCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie, 'a remember cookie was issued');

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $r = $this->withCookie($cookie->getName(), $cookie->getValue())->get($uri);
        return $r;
    }

    private function passwordUser(array $attrs = [], string $role = 'Technician'): User
    {
        $u = User::factory()->create($attrs + ['password' => $this->pw, 'mfa_preference' => 'disabled']);
        $u->assignRole($role);

        return $u;
    }

    public function test_remember_me_still_works_for_a_normal_password_user(): void
    {
        $u = $this->passwordUser();

        $this->rememberedVisit($u)->assertSuccessful();
        $this->assertAuthenticatedAs($u->fresh());
    }

    public function test_remember_me_is_refused_for_a_microsoft_only_user(): void
    {
        $u = $this->passwordUser(['sso_enabled' => true]);
        $this->staffConnection();
        // Password sign-in is allowed while signing in, then staff go Microsoft only.
        $this->post('/login', ['email' => $u->email, 'password' => $this->pw, 'remember' => '1']);
        $cookie = collect($this->app['cookie']->getQueuedCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        Setting::put('sso', ['staff_login' => 'microsoft_only', 'client_login' => 'both']);

        $res = $this->withCookie($cookie->getName(), $cookie->getValue())->get('/dashboard');

        $res->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.remember.refused')->exists());
    }

    public function test_remember_me_is_refused_for_an_sso_user_beyond_the_window_and_allowed_within_it(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician']);
        $u = $this->passwordUser(['sso_enabled' => true, 'saml_connection_id' => $c->id, 'email' => 'bob@contoso.com', 'sso_authenticated_at' => now()->subHours(2)]);

        $this->rememberedVisit($u)->assertSuccessful();
        $this->assertSame('saml', session('auth.via'));
        $this->assertEqualsWithDelta(now()->subHours(2)->getTimestamp(), session('auth.sso_at'), 5);

        $u->forceFill(['sso_authenticated_at' => now()->subHours(13)])->save();
        $this->rememberedVisit($u->fresh())->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertSame('bob@contoso.com', session('login.email'));
    }

    public function test_remember_me_for_an_sso_user_is_untouched_when_the_window_is_off(): void
    {
        $this->window(0);
        $c = $this->staffConnection(['default_role' => 'Technician']);
        $u = $this->passwordUser(['sso_enabled' => true, 'saml_connection_id' => $c->id, 'email' => 'bob@contoso.com', 'sso_authenticated_at' => now()->subYears(1)]);

        $this->rememberedVisit($u)->assertSuccessful();
    }

    public function test_the_remember_cookie_of_an_sso_login_does_not_outlive_the_window(): void
    {
        $this->window(3);
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->withSession(['sso.remember' => true]);
        $res = $this->ssoLogin($c, ['email' => 'alice@contoso.com']);

        $cookie = collect($res->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(time() + 3 * 3600, $cookie->getExpiresTime(), 120);
    }
}
