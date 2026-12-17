<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('domaindash.security_headers.enabled', true) && ! $request->attributes->has('csp_nonce')) {
            // One nonce per request, set before the view renders: Blade (@nonce), Vite tags and Livewire all pick it up.
            $request->attributes->set('csp_nonce', base64_encode(random_bytes(16)));
            Vite::useCspNonce($request->attributes->get('csp_nonce'));
        }

        $response = $next($request);

        if (! config('domaindash.security_headers.enabled', true)) {
            return $response;
        }

        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff', false);
        $headers->set('X-Frame-Options', 'SAMEORIGIN', false);
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin', false);
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=()', false);

        if ($request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains', false);
        }

        $headers->set(
            config('domaindash.security_headers.csp_enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only',
            $this->policy((string) $request->attributes->get('csp_nonce', '')),
            false
        );

        return $response;
    }

    /**
     * Scripts must come from this origin or carry the per-request nonce: no 'unsafe-inline' and no 'unsafe-eval', and
     * inline event-handler attributes are not allowed (see resources/js/dd-csp-bindings.js). Styles keep
     * 'unsafe-inline' because the views use style="" attributes widely (they cannot carry a nonce); style injection is
     * a much smaller risk than script injection. Vite dev-server origins are only allowed when running locally.
     */
    private function policy(string $nonce): string
    {
        $dev = app()->environment('local') ? ' http://localhost:5173 http://127.0.0.1:5173 ws://localhost:5173 ws://127.0.0.1:5173' : '';
        $script = $nonce !== '' ? " 'nonce-{$nonce}'" : '';

        $directives = [
            "default-src 'self'",
            "script-src 'self'{$script}{$dev}",
            "script-src-attr 'none'",
            "style-src 'self' 'unsafe-inline' https://fonts.bunny.net{$dev}",
            "font-src 'self' data: https://fonts.bunny.net",
            "img-src 'self' data: https:",
            "connect-src 'self'{$dev}",
            "object-src 'none'",
            "base-uri 'self'",
            // Chromium also applies form-action to the redirects that follow a submission, and "Log in with Microsoft"
            // POSTs to our own route which then redirects to Microsoft, so that origin must be listed.
            "form-action 'self' https://login.microsoftonline.com",
            "frame-ancestors 'self'",
        ];

        if ($uri = config('domaindash.security_headers.csp_report_uri')) {
            $directives[] = 'report-uri ' . $uri;
        }

        return implode('; ', $directives);
    }
}
