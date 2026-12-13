<?php

namespace Tests\Feature\Microsoft;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Auth\ReauthPolicy;

/** Client Microsoft (OIDC) re-authentication policy, plus the admin setting for both audiences. */
class MicrosoftReauthTest extends MicrosoftTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // About the Microsoft window: take the (shorter) generic idle timeout and maximum length out of the way.
        $d = ['idle_minutes' => 1440, 'max_hours' => 0, 'remember_enabled' => true, 'remember_days' => 90];
        Setting::put(\App\Services\Auth\SessionPolicy::KEY, ['staff' => $d, 'client' => $d]);
    }

    private function window(int $staff, int $client): void
    {
        Setting::put('sso', ['staff_login' => 'both', 'client_login' => 'both', 'staff_reauth_hours' => $staff, 'client_reauth_hours' => $client]);
    }

    private function query(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);

        return $q;
    }

    // ---- authorize request ---------------------------------------------------------------------------------

    public function test_the_authorize_request_carries_max_age_and_prompts_a_first_time_user(): void
    {
        $this->customer('amy@acme.com');

        $q = $this->query($this->begin('amy@acme.com')['url']);

        $this->assertSame((string) (24 * 3600), $q['max_age']);
        $this->assertSame('login', $q['prompt'], 'no Microsoft sign-in recorded yet');
    }

    public function test_no_prompt_when_the_last_microsoft_sign_in_is_fresh_but_max_age_is_still_sent(): void
    {
        $this->customer('amy@acme.com', null, ['sso_authenticated_at' => now()->subHour()]);

        $q = $this->query($this->begin('amy@acme.com')['url']);

        $this->assertSame((string) (24 * 3600), $q['max_age']);
        $this->assertArrayNotHasKey('prompt', $q);
    }

    public function test_prompt_login_when_the_last_sign_in_is_stale(): void
    {
        $this->customer('amy@acme.com', null, ['sso_authenticated_at' => now()->subHours(25)]);

        $this->assertSame('login', $this->query($this->begin('amy@acme.com')['url'])['prompt']);
    }

    public function test_the_login_step_form_uses_the_same_rules(): void
    {
        $this->customer('amy@acme.com', null, ['sso_authenticated_at' => now()->subHours(25)]);

        $res = $this->post(route('login.sso'), ['email' => 'amy@acme.com'])->assertRedirect();
        $q = $this->query($res->headers->get('Location'));
        $this->assertSame('login', $q['prompt']);
        $this->assertSame((string) (24 * 3600), $q['max_age']);
    }

    public function test_window_zero_sends_neither_max_age_nor_prompt_and_does_not_need_auth_time(): void
    {
        $this->window(12, 0);
        $this->customer('amy@acme.com');

        $q = $this->query($this->begin('amy@acme.com')['url']);
        $this->assertArrayNotHasKey('max_age', $q);
        $this->assertArrayNotHasKey('prompt', $q);

        $this->signIn(['auth_time' => null])->assertRedirect(config('fortify.home', '/dashboard'));
        $this->assertAuthenticated();
    }

    // ---- token validation ----------------------------------------------------------------------------------

    public function test_a_token_without_auth_time_is_refused_when_a_window_applies(): void
    {
        $this->customer('amy@acme.com');

        $this->signIn(['auth_time' => null])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertContains('auth_time_missing', $this->failedReasons());
    }

    public function test_a_stale_auth_time_is_refused_audited_and_the_next_attempt_prompts(): void
    {
        $this->customer('amy@acme.com', null, ['sso_authenticated_at' => now()->subMinutes(5)]);

        $this->signIn(['auth_time' => time() - 25 * 3600])->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertContains('reauth_stale', $this->failedReasons());
        $this->assertSame('login', $this->query($this->begin('amy@acme.com')['url'])['prompt']);
    }

    public function test_a_future_auth_time_is_refused_but_clock_skew_is_tolerated(): void
    {
        $this->customer('amy@acme.com');
        $this->signIn(['auth_time' => time() + 3600])->assertRedirect(route('login'));
        $this->assertGuest();

        $this->signIn(['auth_time' => time() + 20])->assertRedirect(config('fortify.home', '/dashboard'));
        $this->assertAuthenticated();
    }

    public function test_a_fresh_auth_time_is_accepted_and_recorded(): void
    {
        $u = $this->customer('amy@acme.com');
        $at = time() - 3 * 3600;

        $this->signIn(['auth_time' => $at])->assertRedirect(config('fortify.home', '/dashboard'));

        $this->assertSame($at, session('auth.sso_at'));
        $this->assertSame($at, $u->fresh()->sso_authenticated_at->getTimestamp());
    }

    // ---- session freshness ---------------------------------------------------------------------------------

    public function test_the_microsoft_session_ends_after_the_client_window(): void
    {
        $this->customer('amy@acme.com');
        $this->signIn()->assertRedirect();
        $this->assertAuthenticated();

        $this->travel(23)->hours();
        $this->nextRequest();
        $this->get('/dashboard')->assertSuccessful();

        $this->travel(2)->hours();
        $this->nextRequest();
        $this->get('/dashboard')->assertRedirect(route('login'))->assertSessionHas('status', ReauthPolicy::MESSAGE);
        $this->assertGuest();
        $this->assertSame('amy@acme.com', session('login.email'));
        $this->get(route('login'))->assertOk()->assertSee('For security, please sign in with Microsoft again.');
    }

    public function test_json_gets_401_for_an_old_microsoft_session(): void
    {
        $this->customer('amy@acme.com');
        $this->signIn()->assertRedirect();
        $this->travel(25)->hours();
        $this->nextRequest();
        $this->withSession([\App\Services\Auth\SessionPolicy::LAST_ACTIVITY_AT => now()->getTimestamp()]); // only the Microsoft window is under test

        $this->getJson('/dashboard')->assertStatus(401)->assertJson(['message' => ReauthPolicy::MESSAGE]);
        $this->assertGuest();
    }

    public function test_the_staff_window_does_not_end_client_sessions_and_zero_never_does(): void
    {
        $this->window(1, 0);
        $this->customer('amy@acme.com');
        $this->signIn(['auth_time' => null])->assertRedirect();

        $this->travel(30)->days();
        $this->nextRequest();
        $this->withSession([\App\Services\Auth\SessionPolicy::LAST_ACTIVITY_AT => now()->getTimestamp(), \App\Services\Auth\SessionPolicy::LOGIN_AT => now()->getTimestamp()]);
        $this->get('/dashboard')->assertSuccessful();
    }

    // ---- remember me ---------------------------------------------------------------------------------------

    public function test_remember_me_is_refused_for_a_client_user_beyond_the_window(): void
    {
        $pw = \Tests\Support\FakeCredential::password();
        $u = $this->customer('amy@acme.com', null, ['password' => $pw, 'mfa_preference' => 'disabled', 'microsoft_oid' => self::OID, 'microsoft_tid' => self::TID, 'sso_authenticated_at' => now()->subHours(30)]);

        $this->post('/login', ['email' => 'amy@acme.com', 'password' => $pw, 'remember' => '1'])->assertRedirect();
        $cookie = collect($this->app['cookie']->getQueuedCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
        $this->assertNotNull($cookie);
        $this->nextRequest();
        $this->flushSession();

        $this->withCookie($cookie->getName(), $cookie->getValue())->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.remember.refused')->exists());
    }

    // ---- admin setting -------------------------------------------------------------------------------------

    private function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    public function test_defaults_are_12_hours_for_staff_and_24_for_clients(): void
    {
        $this->assertSame(['staff_hours' => 12, 'client_hours' => 24], ReauthPolicy::settings());
    }

    public function test_an_administrator_saves_the_windows_and_it_is_audited(): void
    {
        $this->actingAs($this->admin());

        $this->get(route('admin.sso.index'))->assertOk()->assertSee('Require Microsoft sign-in again');
        $this->post(route('admin.sso.reauth'), ['staff_reauth_hours' => 8, 'client_reauth_hours' => 0])->assertRedirect(route('admin.sso.index'))->assertSessionHasNoErrors();

        $this->assertSame(['staff_hours' => 8, 'client_hours' => 0], ReauthPolicy::settings());
        $log = AuditLog::where('action', 'settings.sso_reauth.updated')->firstOrFail();
        $this->assertSame(12, $log->old_values['staff_reauth_hours'] ?? $log->context['old_values']['staff_reauth_hours'] ?? null);
        $this->assertSame('both', \App\Services\Auth\LoginPolicy::settings()['staff_login'], 'the login-method policy is untouched');
    }

    public function test_values_are_validated(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.sso.reauth'), ['staff_reauth_hours' => -1, 'client_reauth_hours' => 24])->assertSessionHasErrors('staff_reauth_hours');
        $this->post(route('admin.sso.reauth'), ['staff_reauth_hours' => 'x', 'client_reauth_hours' => 99999])->assertSessionHasErrors(['staff_reauth_hours', 'client_reauth_hours']);
        $this->assertSame(12, ReauthPolicy::settings()['staff_hours']);
    }

    public function test_only_administrators_can_change_it(): void
    {
        $tech = User::factory()->create();
        $tech->assignRole('Technician');
        $this->actingAs($tech)->post(route('admin.sso.reauth'), ['staff_reauth_hours' => 1, 'client_reauth_hours' => 1])->assertForbidden();
        $this->assertSame(12, ReauthPolicy::settings()['staff_hours']);

        $this->app['auth']->forgetGuards();
        auth()->logout();
        $this->post(route('admin.sso.reauth'), ['staff_reauth_hours' => 1, 'client_reauth_hours' => 1])->assertRedirect();
        $this->assertSame(12, ReauthPolicy::settings()['staff_hours']);
    }
}
