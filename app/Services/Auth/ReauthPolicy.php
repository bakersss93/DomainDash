<?php

namespace App\Services\Auth;

use App\Models\Setting;
use App\Models\User;
use App\Services\Saml\SsoPolicy;
use Illuminate\Contracts\Session\Session;

/**
 * "Require Microsoft sign-in again after N hours" (staff / clients, 0 = never).
 *
 * The rule is about when MICROSOFT last authenticated the person (SAML AuthnInstant / OIDC auth_time), not when
 * DomainDash last accepted a sign-in. It is enforced three ways:
 *   1. at sign-in start: ForceAuthn / prompt=login when the last authentication is stale, unknown or forced;
 *   2. at the ACS / callback: a sign-in whose authentication instant is older than the window is refused, so a
 *      silently reused Microsoft browser session cannot pass even if Entra ignored the request to prompt;
 *   3. while signed in: the session carries `auth.sso_at` and ends when the window has passed.
 * Stored next to the login-method policy in the `sso` setting (`staff_reauth_hours`, `client_reauth_hours`).
 */
class ReauthPolicy
{
    public const DEFAULT_STAFF_HOURS = 12;
    public const DEFAULT_CLIENT_HOURS = 24;
    public const MAX_HOURS = 8760; // one year
    public const SESSION_KEY = 'auth.sso_at';
    /** Set when a sign-in must prompt Microsoft again (session expired / stale sign-in refused). Consumed at the next sign-in start. */
    public const FORCE_FLAG = 'sso.force_reauth';
    public const MESSAGE = 'For security, please sign in with Microsoft again.';

    /** @return array{staff_hours:int, client_hours:int} */
    public static function settings(): array
    {
        $s = (array) Setting::get('sso', []);

        return [
            'staff_hours' => self::clamp($s['staff_reauth_hours'] ?? self::DEFAULT_STAFF_HOURS),
            'client_hours' => self::clamp($s['client_reauth_hours'] ?? self::DEFAULT_CLIENT_HOURS),
        ];
    }

    private static function clamp(mixed $v): int
    {
        return max(0, min(self::MAX_HOURS, (int) $v));
    }

    /** Window in seconds, null when switched off (0 hours). */
    public static function staffSeconds(): ?int
    {
        $h = self::settings()['staff_hours'];

        return $h > 0 ? $h * 3600 : null;
    }

    public static function clientSeconds(): ?int
    {
        $h = self::settings()['client_hours'];

        return $h > 0 ? $h * 3600 : null;
    }

    public static function secondsFor(User $user): ?int
    {
        return SsoPolicy::isStaff($user) ? self::staffSeconds() : self::clientSeconds();
    }

    public static function skew(): int
    {
        return (int) config('saml.clock_skew', 60);
    }

    /**
     * Judge an authentication instant (unix time) against a window.
     *
     * @return ?string null = acceptable, else 'missing' | 'stale' | 'future'
     */
    public static function judge(?int $instant, ?int $window): ?string
    {
        if ($window === null) {
            return null;
        }
        if ($instant === null) {
            return 'missing';
        }
        if ($instant > now()->getTimestamp() + self::skew()) {
            return 'future';
        }

        return now()->getTimestamp() - $instant > $window + self::skew() ? 'stale' : null;
    }

    /** Should the sign-in start ask Microsoft to prompt (ForceAuthn / prompt=login)? Window off = never (old behaviour). */
    public static function mustPrompt(?User $user, ?int $window): bool
    {
        if ($window === null) {
            return false;
        }

        $last = $user?->sso_authenticated_at;

        return $last === null || now()->getTimestamp() - $last->getTimestamp() > $window;
    }

    /** Has the signed-in SSO session outlived the window? A session with no recorded instant is treated as expired. */
    public static function sessionExpired(User $user, Session $session): bool
    {
        $window = match ($session->get('auth.via')) {
            'saml' => self::staffSeconds(),
            'microsoft' => self::clientSeconds(),
            default => null,
        };
        if ($window === null) {
            return false;
        }
        $at = $session->get(self::SESSION_KEY);

        return ! is_numeric($at) || now()->getTimestamp() - (int) $at > $window;
    }

    /** Remember-me must not carry an SSO user past the window (only where a Microsoft sign-in is actually available). */
    public static function appliesToRemember(User $user): bool
    {
        return $user->sso_enabled && self::secondsFor($user) !== null && LoginPolicy::microsoftRouteFor($user) !== null;
    }

    /** Record a fresh Microsoft authentication on the user (never moves backwards). */
    public static function record(User $user, int $instant): void
    {
        $current = $user->sso_authenticated_at?->getTimestamp() ?? 0;
        if ($instant > $current) {
            $user->forceFill(['sso_authenticated_at' => \Illuminate\Support\Carbon::createFromTimestamp($instant)])->save();
        }
    }

    /** A "keep me logged in" cookie for an SSO user must not outlive the window. */
    public static function capRememberCookie(User $user): void
    {
        $window = self::secondsFor($user);
        $guard = \Illuminate\Support\Facades\Auth::guard(config('fortify.guard', 'web'));
        if ($window !== null && method_exists($guard, 'setRememberDuration')) {
            $guard->setRememberDuration(max(1, intdiv($window, 60)));
        }
    }

    /** Ask the next sign-in to make Microsoft prompt, and show the person why. */
    public static function flagFreshLogin(Session $session): void
    {
        $session->put(self::FORCE_FLAG, true);
    }
}
