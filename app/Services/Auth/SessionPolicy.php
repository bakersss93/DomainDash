<?php

namespace App\Services\Auth;

use App\Models\Setting;
use App\Models\User;
use App\Services\Saml\SsoPolicy;
use Illuminate\Contracts\Session\Session;

/**
 * Sign-in session timeouts for EVERY user (password, SAML, Microsoft, remembered), separately for staff and clients.
 *
 *   idle timeout        minutes without activity before the session ends          (5 - 1440, staff 60 / clients 120)
 *   maximum length      hours after sign-in before the session ends, regardless   (0 = no limit, staff 12 / clients 24)
 *   remember allowed    whether "Keep me logged in" does anything                  (default on)
 *   remember days       how long a "Keep me logged in" cookie is honoured          (1 - 90, staff 7 / clients 30)
 *
 * Stored in the `session_timeouts` setting. Enforced by App\Http\Middleware\EnforceSessionTimeouts; remember-me by
 * App\Listeners\ApplySessionRememberPolicy. This is independent of, and additional to, the Microsoft re-sign-in window
 * (ReauthPolicy): an SSO session ends at whichever limit comes first.
 */
class SessionPolicy
{
    public const KEY = 'session_timeouts';
    public const LOGIN_AT = 'auth.login_at';
    public const LAST_ACTIVITY_AT = 'auth.last_activity_at';
    /** Seconds between writes of the last-activity stamp (limits session churn). */
    public const WRITE_THROTTLE = 60;
    /** The idle warning appears this many seconds before the session ends. */
    public const WARN_SECONDS = 120;

    public const MIN_IDLE = 5;
    public const MAX_IDLE = 1440;
    public const MAX_HOURS = 8760;
    public const MIN_REMEMBER_DAYS = 1;
    public const MAX_REMEMBER_DAYS = 90;

    public const MSG_IDLE = 'You were signed out after a period of inactivity.';
    public const MSG_MAX = 'Your session reached its maximum length. Please sign in again.';
    public const MSG_REMEMBER = 'Your "Keep me logged in" period has ended. Please sign in again.';

    /**
     * Routes that poll in the background. They are still subject to the timeouts (an expired session gets a 401) but
     * never count as activity, so a forgotten open tab cannot keep a session alive.
     *   notifications.summary / admin.notifications.summary   notification centre (polled while a page is open)
     *   admin.sync.status                                     worker heartbeat banner
     *   admin.sync.run                                        sync run progress (every 3 seconds)
     *   me.mfa.status                                         MFA enrolment status check
     *   session.status                                        the idle warning's own countdown check
     */
    public const BACKGROUND_ROUTES = [
        'notifications.summary',
        'admin.notifications.summary',
        'admin.sync.status',
        'admin.sync.run',
        'me.mfa.status',
        'session.status',
    ];

    public static function defaults(): array
    {
        return [
            'staff' => ['idle_minutes' => 60, 'max_hours' => 12, 'remember_enabled' => true, 'remember_days' => 7],
            'client' => ['idle_minutes' => 120, 'max_hours' => 24, 'remember_enabled' => true, 'remember_days' => 30],
        ];
    }

    /** @return array{staff: array<string,mixed>, client: array<string,mixed>} */
    public static function settings(): array
    {
        $stored = (array) Setting::get(self::KEY, []);
        $out = [];
        foreach (self::defaults() as $audience => $defaults) {
            $s = (array) ($stored[$audience] ?? []);
            $out[$audience] = [
                'idle_minutes' => self::clamp($s['idle_minutes'] ?? $defaults['idle_minutes'], self::MIN_IDLE, self::MAX_IDLE),
                'max_hours' => self::clamp($s['max_hours'] ?? $defaults['max_hours'], 0, self::MAX_HOURS),
                'remember_enabled' => (bool) ($s['remember_enabled'] ?? $defaults['remember_enabled']),
                'remember_days' => self::clamp($s['remember_days'] ?? $defaults['remember_days'], self::MIN_REMEMBER_DAYS, self::MAX_REMEMBER_DAYS),
            ];
        }

        return $out;
    }

    private static function clamp(mixed $v, int $min, int $max): int
    {
        return max($min, min($max, (int) $v));
    }

    /** The values that apply to this person (the real signed-in user: impersonation never lends the target's values). */
    public static function forUser(User $user, ?array $settings = null): array
    {
        return ($settings ?? self::settings())[SsoPolicy::isStaff($user) ? 'staff' : 'client'];
    }

    /** Idle seconds, max-length seconds (null = no limit). */
    public static function limits(array $audience): array
    {
        return [
            'idle' => $audience['idle_minutes'] * 60,
            'max' => $audience['max_hours'] > 0 ? $audience['max_hours'] * 3600 : null,
        ];
    }

    /** Largest idle timeout in minutes: Laravel's own session lifetime must never be shorter than this. */
    public static function largestIdleMinutes(?array $settings = null): int
    {
        $s = $settings ?? self::settings();

        return max($s['staff']['idle_minutes'], $s['client']['idle_minutes']);
    }

    /** The login page offers "Keep me logged in" unless NO audience allows it (never depends on the typed email). */
    public static function rememberOffered(): bool
    {
        $s = self::settings();

        return $s['staff']['remember_enabled'] || $s['client']['remember_enabled'];
    }

    /**
     * Seconds left in the session (the sooner of the idle and the maximum-length limit) and which one it is.
     *
     * @return array{remaining:int, reason:'idle'|'max'}
     */
    public static function remaining(Session $session, array $limits, ?int $now = null): array
    {
        $now ??= now()->getTimestamp();
        $last = (int) ($session->get(self::LAST_ACTIVITY_AT) ?? $now);
        $login = (int) ($session->get(self::LOGIN_AT) ?? $now);
        $idle = $limits['idle'] - ($now - $last);
        $max = $limits['max'] === null ? PHP_INT_MAX : $limits['max'] - ($now - $login);

        return $max < $idle
            ? ['remaining' => max(0, $max), 'reason' => 'max']
            : ['remaining' => max(0, $idle), 'reason' => 'idle'];
    }

    /** Remember cookie lifetime in minutes for this user: the configured days, capped by the Microsoft window (strictest wins). */
    public static function rememberMinutes(User $user, array $audience): int
    {
        $minutes = $audience['remember_days'] * 1440;
        if (ReauthPolicy::appliesToRemember($user)) {
            $minutes = min($minutes, max(1, intdiv((int) ReauthPolicy::secondsFor($user), 60)));
        }

        return max(1, $minutes);
    }
}
