<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\M365TenantState;
use App\Services\AuditLogger;
use App\Services\Microsoft\Licensing\LicensingAuth;
use App\Services\Microsoft\Licensing\LicensingException;
use App\Services\Microsoft\Partner\PartnerSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings > Microsoft Partner > Licensing: authorise (partner admin sign-in), disconnect, per-tenant consent and the
 * single redirect URI both flows return to. Administrator only (routes sit in the admin group, see routes/web.php).
 */
class MicrosoftLicensingController extends Controller
{
    public function __construct(private readonly LicensingAuth $auth)
    {
    }

    private function back(string $key, string $message): RedirectResponse
    {
        $redirect = redirect()->route('admin.settings.area', ['area' => 'microsoft-partner', 'tab' => 'licensing'])->with($key, $message);

        return $key === 'partner_error' ? $redirect->with('error_help', \App\Support\Help\HelpHint::LICENSING) : $redirect;
    }

    public function authorise(Request $request): RedirectResponse
    {
        try {
            return redirect()->away($this->auth->beginAuthorise($request->session()));
        } catch (LicensingException $e) {
            return $this->back('partner_error', $e->getMessage());
        }
    }

    public function disconnect(): RedirectResponse
    {
        $before = LicensingAuth::status();
        $this->auth->disconnect();

        AuditLogger::logSystem('m365.disconnect', 'Microsoft 365 licensing authorisation removed.', ['function' => 'm365-authorise', 'automated' => false], [
            'old_values' => ['authorised_upn' => $before['upn']],
        ]);

        return $this->back('success', 'Disconnected. The stored refresh token was deleted. Existing licence data stays until the next sync.');
    }

    public function consent(Request $request, Client $client): RedirectResponse
    {
        $tenant = strtolower(trim((string) $client->microsoft_tenant_id));
        if (! PartnerSettings::isGuid($tenant)) {
            return $this->back('partner_error', 'This client has no valid Microsoft tenant mapped.');
        }

        try {
            return redirect()->away($this->auth->beginConsent($request->session(), $tenant));
        } catch (LicensingException $e) {
            return $this->back('partner_error', $e->getMessage());
        }
    }

    /** The one redirect URI: answers of the authorise sign-in (code) and of the admin consent (admin_consent / error). */
    public function callback(Request $request): RedirectResponse
    {
        $state = $request->query('state');
        $state = is_string($state) ? $state : null;
        $kind = $this->auth->flowKind($request->session(), $state);

        try {
            if ($kind === 'consent') {
                return $this->finishConsent($request, $state);
            }

            if ($request->query('error') && $kind === 'authorise') {
                $request->session()->forget(LicensingAuth::SESSION_KEY);
                AuditLogger::logSystem('m365.authorise.failed', 'Microsoft 365 licensing authorisation was cancelled or refused.', ['function' => 'm365-authorise', 'automated' => false], [
                    'new_values' => ['error' => preg_replace('/[^A-Za-z0-9_]/', '', mb_substr((string) $request->query('error'), 0, 64))],
                ]);

                return $this->back('partner_error', 'Microsoft sign-in was cancelled or refused.');
            }

            $who = $this->auth->completeAuthorise($request->session(), $request->query('code'), $state);
        } catch (LicensingException $e) {
            AuditLogger::logSystem('m365.authorise.failed', 'Microsoft 365 licensing authorisation failed.', ['function' => 'm365-authorise', 'automated' => false], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage(), 'aadsts' => $e->aadsts],
            ]);

            return $this->back('partner_error', $e->getMessage());
        }

        AuditLogger::logSystem('m365.authorise', 'Microsoft 365 licensing authorised.', ['function' => 'm365-authorise', 'automated' => false], [
            'new_values' => ['authorised_name' => $who['name'], 'authorised_upn' => $who['upn']],
        ]);

        return $this->back('success', 'Authorised as '.($who['name'] ?: $who['upn']).'.');
    }

    private function finishConsent(Request $request, ?string $state): RedirectResponse
    {
        $error = $request->query('error');
        try {
            $tenant = $this->auth->completeConsent(
                $request->session(), $state,
                $this->str($request->query('tenant')), $this->str($request->query('admin_consent')), is_string($error) ? $error : null,
            );
        } catch (LicensingException $e) {
            AuditLogger::logSystem('m365.consent.failed', 'Microsoft 365 consent was not granted.', ['function' => 'm365-consent', 'automated' => false], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()],
            ]);

            return $this->back('partner_error', $e->getMessage());
        }

        $client = Client::query()->whereRaw('lower(microsoft_tenant_id) = ?', [$tenant])->first();
        if ($client) {
            $row = M365TenantState::query()->firstOrNew(['client_id' => $client->id]);
            $row->fill([
                'tenant_id' => $tenant, 'consent_status' => M365TenantState::CONSENT_GRANTED,
                'consent_granted_at' => now(), 'consent_checked_at' => now(),
            ]);
            if ($row->last_error_reason === 'consent_required') {
                $row->fill(['last_error_reason' => null, 'last_error' => null]);
            }
            $row->save();
        }

        AuditLogger::logSystem('m365.consent', 'Microsoft 365 consent granted in a customer tenant.', ['function' => 'm365-consent', 'automated' => false], [
            'new_values' => ['tenant_id' => $tenant, 'client_id' => $client?->id],
        ]);

        return $this->back('success', 'Consent granted'.($client ? " for {$client->business_name}" : '').'. Use Sync now to read its licences.');
    }

    private function str(mixed $v): ?string
    {
        return is_string($v) ? $v : null;
    }
}
