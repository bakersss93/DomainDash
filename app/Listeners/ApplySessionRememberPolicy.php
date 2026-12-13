<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Auth\SessionPolicy;
use App\Support\Monitoring\SystemEventAuditor;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Auth;

/**
 * Session timeouts at the moment of sign-in (the Login event fires for every method: password, two-factor completion,
 * SAML, Microsoft and a session restored from the "Keep me logged in" cookie).
 *
 *   - stamps `auth.login_at` and `auth.last_activity_at`, the clocks EnforceSessionTimeouts reads;
 *   - a fresh login with "Keep me logged in": audience allows it -> cookie lifetime = configured days (capped by the
 *     Microsoft re-sign-in window, strictest wins) and `users.remember_issued_at` = now; audience does not -> the flag is
 *     ignored (no cookie);
 *   - a session restored from the cookie: refused (and the cookie cleared) when remembering is switched off for the
 *     audience or the cookie is older than the configured days; otherwise it counts as a new sign-in.
 *
 * Laravel's recaller cookie carries no timestamp, so the age is kept server side in `users.remember_issued_at`. It is
 * per user, not per device: a newer "Keep me logged in" sign-in on another device starts the window again.
 */
class ApplySessionRememberPolicy
{
    public function handle(Login $event): ?bool
    {
        if (! app()->bound('request') || ! request()->hasSession() || ! $event->user instanceof User) {
            return null;
        }

        $user = $event->user;
        $session = request()->session();
        $guard = Auth::guard($event->guard);
        $audience = SessionPolicy::forUser($user);
        $viaRemember = method_exists($guard, 'viaRemember') && $guard->viaRemember();

        if ($viaRemember) {
            if (! $audience['remember_enabled']) {
                return $this->refuse($guard, $user, 'remember_disabled');
            }
            $issued = $user->remember_issued_at?->getTimestamp();
            if ($issued === null || now()->getTimestamp() - $issued > $audience['remember_days'] * 86400) {
                return $this->refuse($guard, $user, 'remember_expired');
            }
        } elseif ($event->remember && method_exists($guard, 'getRecallerName')) {
            if ($audience['remember_enabled']) {
                $guard->setRememberDuration(SessionPolicy::rememberMinutes($user, $audience));
                // The cookie was already queued with the default lifetime; queue it again with the right one.
                (fn () => $this->queueRecallerCookie($user))->call($guard);
                User::query()->whereKey($user->getKey())->update(['remember_issued_at' => now()]);
            } else {
                $jar = $guard->getCookieJar();
                $jar->unqueue($guard->getRecallerName());
                $jar->queue($jar->forget($guard->getRecallerName()));
            }
        }

        $now = now()->getTimestamp();
        $session->put([SessionPolicy::LOGIN_AT => $now, SessionPolicy::LAST_ACTIVITY_AT => $now]);

        return null;
    }

    /** Signing out (any reason) ends the remembered sign-in too. */
    public function handleLogout(Logout $event): void
    {
        if ($event->user instanceof User) {
            User::query()->whereKey($event->user->getKey())->update(['remember_issued_at' => null]);
        }
    }

    private function refuse($guard, User $user, string $reason): bool
    {
        $guard->logout(); // forgets the cookie and cycles the remember token
        $session = request()->session();
        $session->invalidate();
        $session->regenerateToken();
        $session->put('login.email', strtolower((string) $user->email));
        $session->flash('status', SessionPolicy::MSG_REMEMBER);

        SystemEventAuditor::auth('auth.remember.refused', "Remember-me sign-in refused ({$reason}) for {$user->email}", $user->email, ['reason' => $reason]);

        return false;
    }
}
