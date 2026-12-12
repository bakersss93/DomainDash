<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Services\AuditLogger;
use App\Services\Auth\SessionPolicy;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Administrator-only (route group `role:Administrator`): idle timeout, maximum session length and "Keep me logged in" per audience. */
class SessionSettingsController extends Controller
{
    public function update(Request $request)
    {
        $idle = 'required|integer|min:'.SessionPolicy::MIN_IDLE.'|max:'.SessionPolicy::MAX_IDLE;
        $hours = 'required|integer|min:0|max:'.SessionPolicy::MAX_HOURS;
        $days = 'required|integer|min:'.SessionPolicy::MIN_REMEMBER_DAYS.'|max:'.SessionPolicy::MAX_REMEMBER_DAYS;

        $data = $request->validate([
            'staff' => 'required|array',
            'staff.idle_minutes' => $idle,
            'staff.max_hours' => $hours,
            'staff.remember_enabled' => 'nullable|boolean',
            'staff.remember_days' => $days,
            'client' => 'required|array',
            'client.idle_minutes' => $idle,
            'client.max_hours' => $hours,
            'client.remember_enabled' => 'nullable|boolean',
            'client.remember_days' => $days,
        ]);

        $new = [];
        foreach (['staff' => 'Staff', 'client' => 'Clients'] as $audience => $label) {
            $a = $data[$audience];
            $new[$audience] = [
                'idle_minutes' => (int) $a['idle_minutes'],
                'max_hours' => (int) $a['max_hours'],
                'remember_enabled' => (bool) ($a['remember_enabled'] ?? false),
                'remember_days' => (int) $a['remember_days'],
            ];
            if ($new[$audience]['max_hours'] > 0 && $new[$audience]['max_hours'] * 60 < $new[$audience]['idle_minutes']) {
                throw ValidationException::withMessages(["{$audience}.max_hours" => "{$label}: the maximum session length must not be shorter than the idle timeout (or use 0 for no limit)."]);
            }
        }

        $before = SessionPolicy::settings();
        Setting::put(SessionPolicy::KEY, $new);

        AuditLogger::logSystem('settings.session_timeouts.updated', 'Updated sign-in session timeouts', ['function' => 'sessions'], [
            'old_values' => $before,
            'new_values' => $new,
        ]);

        return redirect()->route('admin.settings.area', ['area' => 'mfa', 'tab' => 'sessions'])->with('status', 'Session timeout settings saved.');
    }
}
