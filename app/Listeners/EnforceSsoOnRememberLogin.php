<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Auth\LoginPolicy;
use App\Services\Auth\ReauthPolicy;
use App\Services\Saml\SsoPolicy;
use App\Support\Monitoring\SystemEventAuditor;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Auth;

/**
 * "Keep me logged in" must not be a way around single sign-on.
 *
 * A remember-me (recaller cookie) login skips both the Microsoft sign-in and the login-method policy, so it is checked
 * here, on the Login event Laravel fires when the cookie restores a session:
 *   - password sign-in is not allowed for this user (Microsoft only, no exception): refused, the person signs in with Microsoft;
 *   - the user is SSO-enabled and the re-authentication window applies: honoured only while their last Microsoft
 *     sign-in is inside the window (and then the SSO session rules are restored, so it ends when the window passes);
 *   - anyone else (normal password users): unchanged.
 * A refusal logs the cookie out, ends the session and sends the person to the login page (the `auth` middleware does the
 * redirect or the 401, because the user is gone). Returns false so later Login listeners (audit "Signed in") do not run.
 */
class EnforceSsoOnRememberLogin
{
    public function handle(Login $event): ?bool
    {
        if (! app()->bound('request') || ! request()->hasSession()) {
            return null;
        }
        $guard = Auth::guard($event->guard);
        if (! method_exists($guard, 'viaRemember') || ! $guard->viaRemember() || ! $event->user instanceof User) {
            return null;
        }

        $user = $event->user;
        $session = request()->session();

        if (! LoginPolicy::passwordAllowed($user)) {
            return $this->refuse($guard, $user, 'password_not_allowed');
        }

        if (ReauthPolicy::appliesToRemember($user)) {
            $last = $user->sso_authenticated_at?->getTimestamp();
            $window = ReauthPolicy::secondsFor($user);
            if ($last === null || time() - $last > $window) {
                return $this->refuse($guard, $user, 'reauth_window_passed');
            }

            // Inside the window: restore the SSO session rules so per-request revalidation and expiry apply.
            if (SsoPolicy::isStaff($user) && $user->saml_connection_id !== null) {
                $session->put(['auth.via' => 'saml', 'auth.saml_connection_id' => $user->saml_connection_id]);
            } elseif (! SsoPolicy::isStaff($user) && $user->microsoft_oid !== null) {
                $session->put(['auth.via' => 'microsoft', 'auth.microsoft_oid' => $user->microsoft_oid, 'auth.microsoft_tid' => $user->microsoft_tid]);
            } else {
                return $this->refuse($guard, $user, 'not_linked');
            }
            $session->put([ReauthPolicy::SESSION_KEY => $last, 'auth.mfa_satisfied' => false]);
        }

        return null;
    }

    private function refuse($guard, User $user, string $reason): bool
    {
        $guard->logout(); // also queues removal of the remember cookie and cycles the remember token
        $session = request()->session();
        $session->invalidate();
        $session->regenerateToken();
        $session->put('login.email', strtolower((string) $user->email));
        ReauthPolicy::flagFreshLogin($session);
        $session->flash('status', ReauthPolicy::MESSAGE);

        SystemEventAuditor::auth('auth.remember.refused', "Remember-me sign-in refused ({$reason}) for {$user->email}", $user->email, ['reason' => $reason]);

        return false;
    }
}
