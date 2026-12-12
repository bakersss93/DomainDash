<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Auth\SessionPolicy;
use App\Support\Monitoring\SystemEventAuditor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

/**
 * Idle timeout and maximum session length for every signed-in web request (see SessionPolicy).
 *
 * Runs BEFORE ApplyImpersonation, so the person being timed is the real signed-in user: while an administrator
 * impersonates someone, the administrator's own (staff) limits apply, never the target's.
 *
 * A session with no clocks yet (it predates this feature, or was created without a Login event) starts its clocks now.
 * Background polling routes (SessionPolicy::BACKGROUND_ROUTES) are checked but never refresh the activity clock; the
 * clock is written at most once a minute to avoid rewriting the session on every request.
 */
class EnforceSessionTimeouts
{
    public function handle(Request $request, Closure $next)
    {
        $guard = Auth::guard('web');
        $user = $guard->user();

        if (! $user instanceof User) {
            return $next($request);
        }

        $session = $request->session();
        $now = now()->getTimestamp();
        $settings = SessionPolicy::settings();
        $audience = SessionPolicy::forUser($user, $settings);
        $limits = SessionPolicy::limits($audience);

        if (! is_numeric($session->get(SessionPolicy::LOGIN_AT))) {
            $session->put(SessionPolicy::LOGIN_AT, $now);
        }
        $last = $session->get(SessionPolicy::LAST_ACTIVITY_AT);
        if (! is_numeric($last)) {
            $last = $now;
            $session->put(SessionPolicy::LAST_ACTIVITY_AT, $now);
        }

        if ($now - (int) $last > $limits['idle']) {
            return $this->end($request, $guard, $user, 'idle');
        }
        if ($limits['max'] !== null && $now - (int) $session->get(SessionPolicy::LOGIN_AT) > $limits['max']) {
            return $this->end($request, $guard, $user, 'max');
        }

        // "Keep me logged in" was switched off for this audience: drop the cookie (and every other device's) now.
        if (! $audience['remember_enabled'] && $request->cookies->has($guard->getRecallerName())) {
            $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();
            User::query()->whereKey($user->getKey())->update(['remember_issued_at' => null]);
            Cookie::queue(Cookie::forget($guard->getRecallerName()));
        }

        if (! $request->routeIs(SessionPolicy::BACKGROUND_ROUTES) && $now - (int) $last >= SessionPolicy::WRITE_THROTTLE) {
            $session->put(SessionPolicy::LAST_ACTIVITY_AT, $now);
        }

        // For the idle warning in the layout and the status endpoint (what applies to the real user).
        $request->attributes->set('session_limits', $limits);

        return $next($request);
    }

    private function end(Request $request, $guard, User $user, string $reason)
    {
        $email = (string) $user->email;
        $message = $reason === 'idle' ? SessionPolicy::MSG_IDLE : SessionPolicy::MSG_MAX;

        $guard->logout(); // forgets the "Keep me logged in" cookie too, otherwise the login page would sign the person straight back in
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        SystemEventAuditor::auth(
            $reason === 'idle' ? 'auth.session.idle_timeout' : 'auth.session.max_length',
            ($reason === 'idle' ? 'Signed out after inactivity: ' : 'Signed out at the maximum session length: ').$email,
            $email,
        );

        if ($request->expectsJson() || $request->is('api/*') || $request->is('livewire/*') || $request->hasHeader('X-Livewire')) {
            return response()->json(['message' => $message, 'reason' => $reason === 'idle' ? 'idle_timeout' : 'max_length'], 401);
        }

        $request->session()->put('login.email', strtolower($email));
        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->route('login')->with('status', $message);
    }
}
