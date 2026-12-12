<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\SamlConnection;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Auth\ReauthPolicy;
use App\Services\Saml\SamlDiagnostics;
use App\Services\Saml\SamlException;
use App\Services\Saml\SamlIdentity;
use App\Services\Saml\SamlService;
use App\Services\Saml\SamlUserProvisioner;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Throwable;

class SamlController extends Controller
{
    public function __construct(private SamlService $saml, private SamlUserProvisioner $provisioner, private SamlDiagnostics $diagnostics)
    {
    }

    /** SP metadata: public, contains no secrets. */
    public function metadata(SamlConnection $connection)
    {
        return response($this->saml->metadataXml($connection), 200, ['Content-Type' => 'application/samlmetadata+xml; charset=UTF-8']);
    }

    public function login(Request $request, SamlConnection $connection)
    {
        abort_unless($connection->enabled, 404);

        $return = (string) $request->query('return', '');
        $return = ($return !== '' && str_starts_with($return, '/') && ! str_starts_with($return, '//') && ! str_contains($return, '\\')) ? $return : null;

        // "Keep me logged in" was chosen on the login page; it rides with the pending request (the ACS has no session).
        $remember = (bool) $request->session()->pull('sso.remember', false);

        // Re-authentication policy: make Microsoft prompt again when this person's last Microsoft sign-in is older than
        // the window, was never recorded, or the session was just ended / refused for being stale.
        $window = ReauthPolicy::staffSeconds();
        $forced = (bool) $request->session()->pull(ReauthPolicy::FORCE_FLAG, false);
        $email = strtolower(trim((string) $request->session()->get('login.email', '')));
        $user = $email !== '' ? User::query()->whereRaw('lower(email) = ?', [$email])->first() : null;
        $forceReauth = $window !== null && ($forced || ReauthPolicy::mustPrompt($user, $window));

        return redirect()->away($this->saml->beginLogin($connection, $return, $remember, $forceReauth));
    }

    public function acs(Request $request, SamlConnection $connection)
    {
        $email = null;
        $identity = null;
        $remember = false;

        try {
            abort_unless($connection->enabled, 404);

            [$identity, $returnTo, $remember] = $this->saml->consume($connection, (string) $request->input('SAMLResponse', ''));
            $email = $identity->email;
            $user = $this->provisioner->resolve($connection, $identity);
        } catch (SamlException $e) {
            return $this->fail($connection, $e, $email, $identity);
        } catch (Throwable $e) {
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException) {
                throw $e;
            }
            report($e);

            return $this->fail($connection, new SamlException('Sign-in failed. Please try again or contact your administrator.', 'exception', ['error' => class_basename($e)]), $email, $identity);
        }

        return $this->completeLogin($request, $connection, $user, $identity, $returnTo, $remember);
    }

    private function completeLogin(Request $request, SamlConnection $c, User $user, SamlIdentity $identity, ?string $returnTo, bool $remember = false)
    {
        // When Microsoft really authenticated the person (AuthnInstant); the session ends once this is older than the window.
        $ssoAt = $identity->authnInstant ?? time();
        ReauthPolicy::record($user, $ssoAt);

        // Entra enforced MFA/conditional access, or DomainDash must still challenge locally.
        if (! $c->skip_local_mfa && $user->hasConfiguredMfa()) {
            $request->session()->regenerate();
            $request->session()->put(['login.id' => $user->getKey(), 'login.remember' => $remember, 'auth.via_pending' => [
                'via' => 'saml', 'user_id' => $user->getKey(), 'keys' => ['auth.saml_connection_id' => $c->id, ReauthPolicy::SESSION_KEY => $ssoAt],
            ]]);
            $this->audit('sso.login.mfa_pending', $c, $user->email, "SSO identity accepted for {$user->email}; local MFA challenge required", $user);
            $this->diagnose($c, 'success', 'mfa_pending', $identity, $user->email);

            return redirect()->route('two-factor.login');
        }

        if ($remember) {
            ReauthPolicy::capRememberCookie($user);
        }
        Auth::guard(config('fortify.guard', 'web'))->login($user, $remember);
        $request->session()->regenerate();
        $request->session()->forget(ReauthPolicy::FORCE_FLAG);
        $request->session()->put([
            'auth.via' => 'saml',
            ReauthPolicy::SESSION_KEY => $ssoAt,
            'auth.saml_connection_id' => $c->id,
            'auth.mfa_satisfied' => (bool) $c->skip_local_mfa,
        ]);

        $this->audit('sso.login.success', $c, $user->email, "SSO login for {$user->email} via {$c->name}", $user, [
            'roles' => $user->getRoleNames()->all(),
            'object_id' => $identity->objectId,
        ]);

        $this->diagnose($c, 'success', 'success', $identity, $user->email);

        return redirect()->intended($returnTo ?: config('fortify.home', '/dashboard'));
    }

    private function fail(SamlConnection $c, SamlException $e, ?string $email, ?SamlIdentity $identity = null)
    {
        $email ??= $identity?->email ?? ($e->claims['email'] ?? null);
        $this->diagnose($c, 'failure', $e->reason, $identity, $email, $e->claims);

        $this->audit('sso.login.failed', $c, $email, "SSO login refused ({$e->reason}) via {$c->name}", null, ['reason' => $e->reason] + $e->context);
        Log::info('SAML login refused', ['connection' => $c->uuid, 'reason' => $e->reason]);

        // A stale Microsoft sign-in was reused: the next attempt must make Microsoft prompt.
        if ($e->reason === 'reauth_stale') {
            ReauthPolicy::flagFreshLogin(request()->session());
        }

        return redirect()->route('login')->withErrors(['email' => $e->getMessage()]);
    }

    /** Staff-only "Last sign-in attempts" entry. Must never break or delay the sign-in outcome. */
    private function diagnose(SamlConnection $c, string $outcome, string $reason, ?SamlIdentity $identity, ?string $email, ?array $claims = null): void
    {
        try {
            $roles = $identity ? $this->provisioner->rolesFor($c, $identity) : [];
            $this->diagnostics->record($c, $outcome, $reason, $identity, $claims, $email, $roles);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function audit(string $action, SamlConnection $c, ?string $email, string $description, ?User $user, array $extra = []): void
    {
        AuditLogger::logSystem($action, $description, [
            'function' => 'sso',
            'service' => 'saml',
            'automated' => false,
            'connection' => $c->uuid,
            'connection_name' => $c->name,
            'connection_type' => $c->type,
        ] + $extra, ['user_email' => $email ?? $user?->email]);
    }
}
