<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\RecoveryCode;
use Laravel\Fortify\TwoFactorAuthenticationProvider;

class UserSettingsController extends Controller
{
    public function toggleDark(Request $request)
    {
        $user = $request->user();
        $user->dark_mode = ! (bool) $user->dark_mode;
        $user->save();

        return back();
    }

    public function accountDetails(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'name' => $user->name,
            'email' => $user->email,
            'mfa_configured' => $user->hasConfiguredMfa(),
            'microsoft' => [
                'linked' => $user->microsoft_oid !== null,
                'tenant_id' => $user->microsoft_tid,
                'upn' => $user->microsoft_oid !== null ? $user->email : null,
                'linked_at' => optional($user->microsoft_linked_at)->toIso8601String(),
            ],
        ]);
    }

    public function updateAccount(Request $request): JsonResponse
    {
        $user = $request->user();

        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user->id)],
            'current_password' => ['nullable', 'string'],
        ])->validate();

        $emailChanged = strcasecmp($data['email'], (string) $user->email) !== 0;

        if ($emailChanged) {
            // Changing the sign-in/reset address requires re-proving the password.
            if (empty($data['current_password']) || ! Hash::check($data['current_password'], $user->password)) {
                return response()->json(['message' => 'Enter your current password to change your email address.'], 422);
            }
        }

        $user->forceFill([
            'name' => $data['name'],
            'email' => $data['email'],
        ])->save();

        if ($emailChanged) {
            \App\Support\SessionRevoker::revoke($user, $request->session()->getId());
        }

        return response()->json(['updated' => true]);
    }

    public function changePassword(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $user = $request->user();

        $data = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::defaults(), 'confirmed'],
            'mfa_code' => ['nullable', 'string'],
        ])->validate();

        if (! Hash::check($data['current_password'], $user->password)) {
            return response()->json(['message' => 'The current password is incorrect.'], 422);
        }

        if ($user->hasConfiguredMfa()) {
            if (empty($data['mfa_code'])) {
                return response()->json(['message' => 'Enter your MFA code to change password.'], 422);
            }

            $this->assertValidMfaCode($user, $data['mfa_code'], $provider);
        }

        $user->forceFill([
            'password' => Hash::make($data['password']),
            'remember_token' => \Illuminate\Support\Str::random(60),
        ])->save();

        \App\Support\SessionRevoker::revoke($user, $request->session()->getId());

        return response()->json(['updated' => true]);
    }

    public function reEnrollMfa(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $user = $request->user();

        if ($user->mfa_preference === 'disabled' && ! $user->requiresMfa()) {
            return response()->json(['message' => 'MFA is disabled for this account.'], 422);
        }

        $data = Validator::make($request->all(), [
            'mfa_code' => ['nullable', 'string'],
        ])->validate();

        if ($user->hasConfiguredMfa()) {
            if (empty($data['mfa_code'])) {
                return response()->json(['message' => 'Enter your current MFA code to re-enroll MFA.'], 422);
            }

            $this->assertValidMfaCode($user, $data['mfa_code'], $provider);
        }

        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'mfa_prompted_at' => null,
        ])->save();

        $request->session()->put('mfa.setup', [
            'show' => true,
            'required' => $user->mfa_preference === 'enforced',
        ]);

        return response()->json(['reenroll' => true]);
    }

    public function mfaSetupStatus(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->hasConfiguredMfa()) {
            return response()->json([
                'configured' => true,
            ]);
        }

        if (empty($user->two_factor_secret)) {
            return response()->json([
                'configured' => false,
                'ready' => false,
            ]);
        }

        return response()->json([
            'configured' => false,
            'ready' => true,
            'qr_svg' => $user->twoFactorQrCodeSvg(),
            'setup_key' => decrypt($user->two_factor_secret),
        ]);
    }

    public function startMfaSetup(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $user = $request->user();

        if ($user->mfa_preference === 'disabled' && ! $user->requiresMfa()) {
            return response()->json(['message' => 'MFA is disabled for this account.'], 422);
        }

        if ($user->hasConfiguredMfa()) {
            return response()->json([
                'configured' => true,
            ]);
        }

        $secret = $provider->generateSecretKey();
        $recoveryCodes = Collection::times(8, fn () => RecoveryCode::generate())->all();

        $user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt(json_encode($recoveryCodes)),
            'two_factor_confirmed_at' => null,
        ])->save();

        return response()->json([
            'configured' => false,
            'ready' => true,
            'qr_svg' => $user->twoFactorQrCodeSvg(),
            'setup_key' => decrypt($user->two_factor_secret),
        ]);
    }

    public function confirmMfaSetup(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (empty($user->two_factor_secret)) {
            return response()->json(['message' => 'Start MFA setup before confirming the code.'], 422);
        }

        // Only an unconfirmed enrolment can be confirmed; otherwise this would re-reveal the recovery codes.
        if ($user->two_factor_confirmed_at !== null) {
            return response()->json(['message' => 'Multi-factor authentication is already set up.'], 409);
        }

        $valid = $provider->verify(decrypt($user->two_factor_secret), $data['code']);

        if (! $valid) {
            return response()->json(['message' => 'That code is invalid or has already been used. Wait for the next code from your authenticator app and try again.'], 422);
        }

        $user->forceFill([
            'two_factor_confirmed_at' => now(),
            'mfa_prompted_at' => now(),
        ])->save();

        $request->session()->forget('mfa.setup');

        // The plain recovery codes are only ever returned here (once, right after enrolment is confirmed)
        // and by regenerateRecoveryCodes(); the stored copy is encrypted at rest.
        return response()->json([
            'configured' => true,
            'recovery_codes' => $this->storedRecoveryCodes($user),
        ]);
    }

    /** Replace the recovery codes after proving possession of the authenticator (current TOTP code, not a recovery code). */
    public function regenerateRecoveryCodes(Request $request, TwoFactorAuthenticationProvider $provider): JsonResponse
    {
        $user = $request->user();

        if (! $user->hasConfiguredMfa()) {
            return response()->json(['message' => 'Set up MFA before generating recovery codes.'], 422);
        }

        $data = Validator::make($request->all(), [
            'mfa_code' => ['required', 'string'],
        ])->validate();

        $this->assertValidMfaCode($user, $data['mfa_code'], $provider);

        $codes = Collection::times(8, fn () => RecoveryCode::generate())->all();
        $user->forceFill(['two_factor_recovery_codes' => encrypt(json_encode($codes))])->save();

        \App\Support\Monitoring\SystemEventAuditor::auth(
            'auth.mfa_recovery_regenerated',
            'MFA recovery codes regenerated: ' . $user->email,
            $user->email
        );

        return response()->json(['recovery_codes' => $codes]);
    }

    /** @return array<int, string> */
    private function storedRecoveryCodes($user): array
    {
        if (empty($user->two_factor_recovery_codes)) {
            return [];
        }

        try {
            return array_values((array) json_decode(decrypt($user->two_factor_recovery_codes), true));
        } catch (\Throwable) {
            return [];
        }
    }

    public function dismissMfaPrompt(Request $request)
    {
        $user = $request->user();

        if ($user->mfa_preference !== 'enabled' || $user->requiresMfa()) {
            return response()->json(['message' => 'This prompt cannot be dismissed.'], 422);
        }

        $user->forceFill([
            'mfa_prompted_at' => now(),
        ])->save();

        $request->session()->forget('mfa.setup');

        return response()->json(['dismissed' => true]);
    }

    private function assertValidMfaCode($user, string $code, TwoFactorAuthenticationProvider $provider): void
    {
        $valid = $provider->verify(decrypt($user->two_factor_secret), $code);

        if (! $valid) {
            throw new \Illuminate\Validation\ValidationException(
                Validator::make([], []),
                response()->json(['message' => 'That code is invalid or has already been used. Wait for the next code from your authenticator app and try again.'], 422)
            );
        }
    }
}
