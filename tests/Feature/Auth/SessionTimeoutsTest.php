<?php

namespace Tests\Feature\Auth;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Models\User;
use App\Services\Auth\ReauthPolicy;
use App\Services\Auth\SessionPolicy;
use Tests\Feature\Sso\SsoTestCase;
use Tests\Support\FakeCredential;

/** Idle timeout, maximum session length and "Keep me logged in" limits for every audience. */
class SessionTimeoutsTest extends SsoTestCase
{
    private string $pw;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pw = FakeCredential::password();
    }

    private function settings(array $staff = [], array $client = []): void
    {
        $d = SessionPolicy::defaults();
        Setting::put(SessionPolicy::KEY, ['staff' => $staff + $d['staff'], 'client' => $client + $d['client']]);
    }

    private function person(string $role = 'Technician', array $attrs = []): User
    {
        $u = User::factory()->create($attrs + ['password' => $this->pw, 'mfa_preference' => 'disabled']);
        $u->assignRole($role);

        return $u;
    }

    private function signIn(User $u, bool $remember = false)
    {
        $res = $this->post('/login', ['email' => $u->email, 'password' => $this->pw] + ($remember ? ['remember' => '1'] : []));
        $this->assertAuthenticated();

        return $res;
    }

    private function visit(string $uri = '/dashboard', array $headers = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders($headers)->get($uri);
    }

    /** The cookie as the app queued it (unencrypted), which is what withCookie() expects. */
    private function queuedRememberCookie()
    {
        return collect($this->app['cookie']->getQueuedCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
    }

    private function rememberCookie($res)
    {
        return collect($res->headers->getCookies())->first(fn ($c) => str_starts_with($c->getName(), 'remember_web_'));
    }

    // ---- defaults ----------------------------------------------------------------------------------------------------

    public function test_defaults(): void
    {
        $s = SessionPolicy::settings();
        $this->assertSame(['idle_minutes' => 60, 'max_hours' => 12, 'remember_enabled' => true, 'remember_days' => 7], $s['staff']);
        $this->assertSame(['idle_minutes' => 120, 'max_hours' => 24, 'remember_enabled' => true, 'remember_days' => 30], $s['client']);
        $this->assertSame(120, SessionPolicy::largestIdleMinutes());
        $this->settings(['idle_minutes' => 300]);
        $this->assertSame(300, SessionPolicy::largestIdleMinutes());
    }

    // ---- idle timeout --------------------------------------------------------------------------------------------------

    public function test_a_password_session_ends_after_the_idle_timeout(): void
    {
        $u = $this->person();
        $this->signIn($u);
        $this->assertNotNull(session(SessionPolicy::LOGIN_AT));

        $this->travel(59)->minutes();
        $this->visit()->assertSuccessful();

        $this->travelBack();
        $this->post('/logout');
        $this->signIn($u); // fresh clocks
        $this->travel(61)->minutes();
        $this->visit()->assertRedirect(route('login'))->assertSessionHas('status', SessionPolicy::MSG_IDLE);
        $this->assertGuest();
        $this->assertSame($u->email, session('login.email'));
        $this->assertTrue(AuditLog::where('action', 'auth.session.idle_timeout')->exists());
    }

    public function test_the_login_page_after_a_timeout_shows_the_message_and_prefills_the_email(): void
    {
        $u = $this->person();
        $this->signIn($u);
        $this->travel(61)->minutes();
        $this->visit()->assertRedirect(route('login'));

        $this->get(route('login'))->assertOk()->assertSee(SessionPolicy::MSG_IDLE)->assertSee('value="'.$u->email.'"', false);
    }

    public function test_activity_extends_the_session(): void
    {
        $u = $this->person();
        $this->signIn($u);

        $this->travel(40)->minutes();
        $this->visit()->assertSuccessful();
        $this->travel(40)->minutes(); // 80 minutes in, but only 40 since the last activity
        $this->visit()->assertSuccessful();
        $this->travel(61)->minutes();
        $this->visit()->assertRedirect(route('login'));
    }

    public function test_background_polling_does_not_count_as_activity(): void
    {
        $u = $this->person();
        $this->signIn($u);

        $this->travel(40)->minutes();
        $this->visit('/notifications/summary')->assertSuccessful();
        $this->travel(40)->minutes();
        $this->visit('/notifications/summary')->assertRedirect(route('login')); // the poll itself is refused too
    }

    public function test_every_documented_polling_route_is_excluded_and_exists(): void
    {
        foreach (SessionPolicy::BACKGROUND_ROUTES as $name) {
            $this->assertTrue(\Illuminate\Support\Facades\Route::has($name), "route {$name} exists");
        }
        $this->assertContains('session.status', SessionPolicy::BACKGROUND_ROUTES);
        $this->assertNotContains('session.keep-alive', SessionPolicy::BACKGROUND_ROUTES);
    }

    public function test_the_session_status_check_does_not_extend_but_keep_alive_does(): void
    {
        $u = $this->person();
        $this->signIn($u);

        $this->travel(50)->minutes();
        $this->visit('/session/status', ['Accept' => 'application/json'])->assertOk()->assertJson(['reason' => 'idle'])
            ->assertJsonPath('remaining', fn ($r) => abs($r - 600) <= 5);
        $this->travel(11)->minutes(); // 61 minutes since the real activity
        $this->visit('/session/status', ['Accept' => 'application/json'])->assertStatus(401);

        $this->signIn($u);
        $this->travel(50)->minutes();
        $this->app['auth']->forgetGuards();
        $this->postJson('/session/keep-alive')->assertOk()->assertJsonPath('remaining', fn ($r) => abs($r - 3600) <= 5);
        $this->travel(50)->minutes();
        $this->visit()->assertSuccessful();
    }

    public function test_json_requests_get_a_401_with_the_message(): void
    {
        $u = $this->person();
        $this->signIn($u);
        $this->travel(61)->minutes();

        $this->visit('/dashboard', ['Accept' => 'application/json'])->assertStatus(401)
            ->assertJson(['message' => SessionPolicy::MSG_IDLE, 'reason' => 'idle_timeout']);
        $this->assertGuest();
    }

    public function test_livewire_style_requests_get_a_401_json(): void
    {
        $u = $this->person();
        $this->signIn($u);
        $this->travel(61)->minutes();
        $this->app['auth']->forgetGuards();

        $this->withHeaders(['X-Livewire' => 'true'])->post('/livewire/update', [])->assertStatus(401)->assertJson(['message' => SessionPolicy::MSG_IDLE]);
    }

    public function test_an_sso_session_also_ends_when_idle(): void
    {
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect();
        $this->assertAuthenticated();
        $this->assertNotNull(session(SessionPolicy::LOGIN_AT));

        $this->travel(30)->minutes();
        $this->visit()->assertSuccessful();
        $this->travel(61)->minutes(); // far inside the 12 hour Microsoft window
        $this->visit()->assertRedirect(route('login'))->assertSessionHas('status', SessionPolicy::MSG_IDLE);
        $this->assertGuest();
    }

    // ---- maximum length ------------------------------------------------------------------------------------------------

    public function test_the_maximum_length_ends_an_active_session(): void
    {
        $this->settings(['idle_minutes' => 1440, 'max_hours' => 2]);
        $u = $this->person();
        $this->signIn($u);

        $this->travel(100)->minutes();
        $this->visit()->assertSuccessful();
        $this->travel(30)->minutes(); // active the whole time, but 130 minutes since sign-in
        $this->visit()->assertRedirect(route('login'))->assertSessionHas('status', SessionPolicy::MSG_MAX);
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.session.max_length')->exists());
    }

    public function test_a_maximum_length_of_zero_means_no_limit(): void
    {
        $this->settings(['idle_minutes' => 1440, 'max_hours' => 0]);
        $u = $this->person();
        $this->signIn($u);
        for ($i = 0; $i < 6; $i++) {
            $this->travel(10)->hours();
            $this->visit()->assertSuccessful();
        }
    }

    public function test_the_maximum_length_json_response(): void
    {
        $this->settings(['idle_minutes' => 1440, 'max_hours' => 1]);
        $this->signIn($this->person());
        $this->travel(50)->minutes();
        $this->visit()->assertSuccessful();
        $this->travel(20)->minutes();

        $this->visit('/dashboard', ['Accept' => 'application/json'])->assertStatus(401)->assertJson(['message' => SessionPolicy::MSG_MAX, 'reason' => 'max_length']);
    }

    // ---- staff versus clients -------------------------------------------------------------------------------------------

    public function test_staff_and_clients_have_their_own_limits(): void
    {
        $staff = $this->person('Technician');
        $client = $this->person('Customer');

        $this->signIn($client);
        $this->travel(90)->minutes(); // client idle default is 120
        $this->visit()->assertSuccessful();

        $this->travelBack();
        $this->post('/logout');
        $this->signIn($staff);
        $this->travel(90)->minutes(); // staff idle default is 60
        $this->visit()->assertRedirect(route('login'));
    }

    public function test_changed_settings_apply_to_existing_sessions(): void
    {
        $u = $this->person('Customer');
        $this->signIn($u);
        $this->settings([], ['idle_minutes' => 10]);
        $this->travel(11)->minutes();

        $this->visit()->assertRedirect(route('login'));
    }

    // ---- impersonation ---------------------------------------------------------------------------------------------------

    public function test_impersonation_uses_the_administrators_timeouts_not_the_targets(): void
    {
        $this->settings(['idle_minutes' => 30], ['idle_minutes' => 1440]);
        $admin = User::factory()->create(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $admin->assignRole('Administrator');
        $target = $this->person('Customer');
        $session = ['impersonate_as' => $target->id, 'impersonator_id' => $admin->id, 'impersonation_started_at' => now()->getTimestamp()];

        $this->actingAs($admin)->withSession($session)->get('/dashboard')->assertOk();
        $this->travel(31)->minutes();
        $this->app['auth']->forgetGuards();
        $this->actingAs($admin)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    // ---- remember me ---------------------------------------------------------------------------------------------------------

    public function test_the_remember_cookie_lifetime_is_capped_per_audience(): void
    {
        $staff = $this->signIn($this->person('Technician'), true);
        $cookie = $this->rememberCookie($staff);
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(time() + 7 * 86400, $cookie->getExpiresTime(), 120);
        $this->post('/logout');

        $client = $this->signIn($this->person('Customer'), true);
        $this->assertEqualsWithDelta(time() + 30 * 86400, $this->rememberCookie($client)->getExpiresTime(), 120);
        $this->post('/logout');

        $this->settings(['remember_days' => 3]);
        $again = $this->signIn($this->person('Technician', ['email' => 'again@example.test']), true);
        $this->assertEqualsWithDelta(time() + 3 * 86400, $this->rememberCookie($again)->getExpiresTime(), 120);
    }

    public function test_remember_issued_at_is_recorded_and_cleared_on_logout(): void
    {
        $u = $this->person();
        $this->signIn($u, true);
        $this->assertEqualsWithDelta(time(), $u->fresh()->remember_issued_at->getTimestamp(), 5);

        $this->post('/logout');
        $this->assertNull($u->fresh()->remember_issued_at);
    }

    /** Sign in with "keep me logged in", then come back with only the cookie. */
    private function cookieOnlyVisit(User $u, string $uri = '/dashboard')
    {
        $this->signIn($u, true);
        $cookie = $this->queuedRememberCookie();
        $this->assertNotNull($cookie, 'a remember cookie was issued');
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return fn () => $this->withCookie($cookie->getName(), $cookie->getValue())->get($uri);
    }

    public function test_a_recaller_inside_the_remember_window_signs_in_as_a_new_login(): void
    {
        $u = $this->person();
        $visit = $this->cookieOnlyVisit($u);
        $this->travel(6)->days();

        $visit()->assertSuccessful();
        $this->assertAuthenticatedAs($u->fresh());
        $this->assertEqualsWithDelta(now()->getTimestamp(), session(SessionPolicy::LOGIN_AT), 5);
    }

    public function test_an_old_recaller_is_rejected_and_the_cookie_is_cleared(): void
    {
        $u = $this->person();
        $visit = $this->cookieOnlyVisit($u);
        $this->travel(8)->days(); // staff limit is 7

        $res = $visit();
        $res->assertRedirect(route('login'))->assertSessionHas('status', SessionPolicy::MSG_REMEMBER);
        $this->assertGuest();
        $this->assertTrue(AuditLog::where('action', 'auth.remember.refused')->exists());
        $cookie = $this->rememberCookie($res);
        $this->assertNotNull($cookie);
        $this->assertLessThan(time(), $cookie->getExpiresTime()); // forget cookie
    }

    public function test_a_recaller_older_than_a_shortened_window_is_rejected(): void
    {
        $u = $this->person('Customer');
        $visit = $this->cookieOnlyVisit($u);
        $this->travel(5)->days();
        $this->settings([], ['remember_days' => 2]);

        $visit()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_recaller_without_a_recorded_issue_time_is_rejected(): void
    {
        $u = $this->person();
        $visit = $this->cookieOnlyVisit($u);
        User::whereKey($u->id)->update(['remember_issued_at' => null]);

        $visit()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_remember_is_ignored_when_it_is_disabled_for_the_audience(): void
    {
        $this->settings(['remember_enabled' => false]);
        $staff = $this->person('Technician');
        $res = $this->signIn($staff, true);

        $cookie = $this->rememberCookie($res);
        $this->assertTrue($cookie === null || $cookie->getExpiresTime() < time(), 'no live remember cookie');
        $this->assertNull($staff->fresh()->remember_issued_at);

        // Clients are unaffected.
        $this->post('/logout');
        $client = $this->signIn($this->person('Customer'), true);
        $this->assertNotNull($this->rememberCookie($client));
    }

    public function test_an_existing_recaller_stops_working_when_remember_is_switched_off(): void
    {
        $u = $this->person();
        $visit = $this->cookieOnlyVisit($u);
        $this->settings(['remember_enabled' => false]);

        $visit()->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_switching_remember_off_clears_the_cookie_of_a_live_session(): void
    {
        $u = $this->person();
        $this->signIn($u, true);
        $cookie = $this->queuedRememberCookie();
        $token = $u->fresh()->remember_token;
        $this->settings(['remember_enabled' => false]);

        $this->app['auth']->forgetGuards();
        $r = $this->withCookie($cookie->getName(), $cookie->getValue())->get('/dashboard');
        $r->assertSuccessful();
        $forget = $this->rememberCookie($r);
        $this->assertNotNull($forget);
        $this->assertLessThan(time(), $forget->getExpiresTime());
        $this->assertNotSame($token, $u->fresh()->remember_token);
        $this->assertNull($u->fresh()->remember_issued_at);
    }

    public function test_an_idle_timeout_also_ends_the_remembered_sign_in(): void
    {
        $u = $this->person();
        $this->signIn($u, true);
        $cookie = $this->queuedRememberCookie();
        $this->travel(61)->minutes();

        $this->app['auth']->forgetGuards();
        $r = $this->withCookie($cookie->getName(), $cookie->getValue())->get('/dashboard');
        $r->assertRedirect(route('login'));
        // The cookie is forgotten, so the login page does not sign the person straight back in.
        $this->assertLessThan(time(), $this->rememberCookie($r)->getExpiresTime());
    }

    public function test_the_microsoft_window_still_caps_the_remember_cookie_when_it_is_stricter(): void
    {
        Setting::put('sso', ['staff_login' => 'both', 'client_login' => 'both', 'staff_reauth_hours' => 3, 'client_reauth_hours' => 24]);
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->withSession(['sso.remember' => true]);
        $res = $this->ssoLogin($c, ['email' => 'alice@contoso.com']);

        $cookie = $this->rememberCookie($res);
        $this->assertNotNull($cookie);
        $this->assertEqualsWithDelta(time() + 3 * 3600, $cookie->getExpiresTime(), 120); // 3 hours, not 7 days
    }

    // ---- composition with the Microsoft re-sign-in window ------------------------------------------------------------------

    public function test_the_stricter_of_the_two_limits_wins_for_sso_sessions(): void
    {
        Setting::put('sso', ['staff_login' => 'both', 'client_login' => 'both', 'staff_reauth_hours' => 1, 'client_reauth_hours' => 24]);
        $this->settings(['idle_minutes' => 1440, 'max_hours' => 0]);
        $c = $this->staffConnection(['default_role' => 'Technician', 'skip_local_mfa' => true]);
        $this->ssoLogin($c, ['email' => 'alice@contoso.com'])->assertRedirect();

        $this->travel(50)->minutes();
        $this->visit()->assertSuccessful();
        $this->travel(20)->minutes();
        $this->visit()->assertRedirect(route('login'))->assertSessionHas('status', ReauthPolicy::MESSAGE);
    }

    // ---- login page ----------------------------------------------------------------------------------------------------------

    public function test_the_login_page_offers_keep_me_logged_in_unless_no_audience_allows_it(): void
    {
        $this->get(route('login'))->assertSee('Keep me logged in');

        $this->settings(['remember_enabled' => false]);
        $this->get(route('login'))->assertSee('Keep me logged in'); // clients still allow it: same page for every email

        $this->settings(['remember_enabled' => false], ['remember_enabled' => false]);
        $this->get(route('login'))->assertDontSee('Keep me logged in');
    }

    // ---- settings --------------------------------------------------------------------------------------------------------------

    private function admin(): User
    {
        $a = User::factory()->create(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $a->assignRole('Administrator');

        return $a;
    }

    private function payload(array $staff = [], array $client = []): array
    {
        return [
            'staff' => $staff + ['idle_minutes' => 45, 'max_hours' => 10, 'remember_enabled' => '1', 'remember_days' => 5],
            'client' => $client + ['idle_minutes' => 90, 'max_hours' => 20, 'remember_enabled' => '0', 'remember_days' => 14],
        ];
    }

    public function test_an_administrator_can_save_audit_logged(): void
    {
        $this->actingAs($this->admin())->post(route('admin.settings.sessions'), $this->payload())
            ->assertRedirect(route('admin.settings.area', ['area' => 'mfa', 'tab' => 'sessions']));

        $s = SessionPolicy::settings();
        $this->assertSame(['idle_minutes' => 45, 'max_hours' => 10, 'remember_enabled' => true, 'remember_days' => 5], $s['staff']);
        $this->assertSame(['idle_minutes' => 90, 'max_hours' => 20, 'remember_enabled' => false, 'remember_days' => 14], $s['client']);

        $log = AuditLog::where('action', 'settings.session_timeouts.updated')->latest('id')->first();
        $this->assertNotNull($log);
    }

    public function test_the_settings_card_renders_on_the_mfa_area(): void
    {
        $this->actingAs($this->admin())->get(route('admin.settings.area', 'mfa'))->assertOk()
            ->assertSee('Sign-in sessions')->assertSee('Idle timeout (minutes)')->assertSee('Maximum session length (hours)')->assertSee('Allow Keep me logged in');
    }

    public function test_only_administrators_can_change_the_settings(): void
    {
        $tech = $this->person('Technician', ['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $this->actingAs($tech)->post(route('admin.settings.sessions'), $this->payload())->assertForbidden();
        $this->assertSame(60, SessionPolicy::settings()['staff']['idle_minutes']);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->post(route('admin.settings.sessions'), $this->payload())->assertRedirect(route('login'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider("invalidPayloads")]
    public function test_invalid_values_are_rejected(array $staff, array $client, string $field): void
    {
        $this->actingAs($this->admin())->post(route('admin.settings.sessions'), $this->payload($staff, $client))->assertSessionHasErrors($field);
        $this->assertSame(60, SessionPolicy::settings()['staff']['idle_minutes']);
        $this->assertFalse(AuditLog::where('action', 'settings.session_timeouts.updated')->exists());
    }

    public static function invalidPayloads(): array
    {
        return [
            'idle too low' => [['idle_minutes' => 4], [], 'staff.idle_minutes'],
            'idle too high' => [[], ['idle_minutes' => 1441], 'client.idle_minutes'],
            'negative max' => [['max_hours' => -1], [], 'staff.max_hours'],
            'remember days zero' => [['remember_days' => 0], [], 'staff.remember_days'],
            'remember days 91' => [[], ['remember_days' => 91], 'client.remember_days'],
            'max shorter than idle' => [['idle_minutes' => 600, 'max_hours' => 5], [], 'staff.max_hours'],
            'not a number' => [['idle_minutes' => 'soon'], [], 'staff.idle_minutes'],
        ];
    }

    public function test_the_settings_are_clamped_when_read_from_a_tampered_row(): void
    {
        Setting::put(SessionPolicy::KEY, ['staff' => ['idle_minutes' => 1, 'max_hours' => -4, 'remember_days' => 500], 'client' => ['idle_minutes' => 99999]]);
        $s = SessionPolicy::settings();
        $this->assertSame(5, $s['staff']['idle_minutes']);
        $this->assertSame(0, $s['staff']['max_hours']);
        $this->assertSame(90, $s['staff']['remember_days']);
        $this->assertSame(1440, $s['client']['idle_minutes']);
    }

    // ---- idle warning -----------------------------------------------------------------------------------------------------------

    public function test_the_layout_carries_the_idle_warning(): void
    {
        $u = $this->person();
        $this->signIn($u);

        $this->visit()->assertSee('id="ddIdleWarning"', false)->assertSee('Stay signed in')->assertSee("You'll be signed out soon", false)
            ->assertSee(route('session.keep-alive'), false);
    }
}
