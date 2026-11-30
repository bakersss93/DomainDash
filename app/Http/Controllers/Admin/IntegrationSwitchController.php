<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Support\Integrations\Integrations;
use App\Support\Settings\SettingsAreas;
use Illuminate\Http\Request;

/**
 * The "Enable <integration>" switch at the top of each integration's settings page.
 * Administrator only (route group `role:Administrator`); every change is audited as integration.enabled /
 * integration.disabled. Credentials are never touched: switching off only hides and stops work.
 */
class IntegrationSwitchController extends Controller
{
    public function update(Request $request, string $integration)
    {
        abort_unless(Integrations::exists($integration), 404);

        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'confirm' => ['nullable', 'boolean'],
        ]);

        $name = Integrations::name($integration);
        $on = (bool) $data['enabled'];
        $was = Integrations::enabled($integration);
        $back = redirect(SettingsAreas::href(Integrations::area($integration)));

        // Synergy Wholesale is most of the product (domains, DNS, hosting, SSL): switching it off needs a deliberate extra step.
        if (! $on && $was && $integration === Integrations::SYNERGY && ! (bool) ($data['confirm'] ?? false)) {
            return $back->withErrors(['confirm' => 'Tick the confirmation box to switch off Synergy Wholesale. Domains, DNS, Hosting and SSL will disappear for everyone.']);
        }

        if ($on === $was) {
            return $back->with('status', $name . ' is already ' . ($on ? 'enabled' : 'disabled') . '.');
        }

        Integrations::set($integration, $on);

        AuditLogger::logSystem(
            $on ? 'integration.enabled' : 'integration.disabled',
            ($on ? 'Enabled ' : 'Disabled ') . $name,
            ['function' => 'integrations', 'integration' => $integration],
            ['old_values' => ['enabled' => $was], 'new_values' => ['enabled' => $on]],
        );

        return $back->with('status', $on
            ? "{$name} is enabled."
            : "{$name} is disabled. Its credentials and data are kept; turn it back on any time.");
    }
}
