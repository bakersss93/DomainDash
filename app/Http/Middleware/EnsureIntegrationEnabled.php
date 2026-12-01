<?php

namespace App\Http\Middleware;

use App\Support\Integrations\Integrations;
use App\Support\Settings\SettingsAreas;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware `integration:<key>` (one or more keys; ALL must be on; `{param}` reads the key from a route parameter).
 *
 * While an integration is switched off its pages and actions do not exist:
 *   - API / JSON callers get 404 with a JSON message naming the integration,
 *   - an Administrator opening a page (GET) is sent to that integration's settings page with a message,
 *   - everyone else, and every non-GET request, gets a plain 404.
 */
class EnsureIntegrationEnabled
{
    public function handle(Request $request, Closure $next, string ...$keys): Response
    {
        foreach ($keys as $key) {
            // `integration:{provider}` takes the key from that route parameter (halo / itglue asset routes).
            if (str_starts_with($key, '{')) {
                $key = (string) $request->route(trim($key, '{}'));
                if (! Integrations::exists($key)) {
                    abort(404);
                }
            }

            if (Integrations::enabled($key)) {
                continue;
            }

            $name = Integrations::name($key);

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => "The {$name} integration is switched off, so this endpoint is not available.",
                    'integration' => $key,
                ], 404);
            }

            if ($request->isMethod('GET') && $request->user()?->hasRole('Administrator')) {
                return redirect(SettingsAreas::href(Integrations::area($key)))
                    ->with('error', "{$name} is switched off. Turn it on here to use this area.");
            }

            abort(404);
        }

        return $next($request);
    }
}
