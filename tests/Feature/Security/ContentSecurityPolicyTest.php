<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function csp(string $path = '/login'): array
    {
        $r = $this->get($path);
        $header = $r->headers->get('Content-Security-Policy') ?? $r->headers->get('Content-Security-Policy-Report-Only');
        $this->assertNotNull($header);

        return [$r, (string) $header];
    }

    public function test_policy_has_no_unsafe_script_sources_and_carries_a_nonce(): void
    {
        [$r, $csp] = $this->csp();
        $script = collect(explode(';', $csp))->map(fn ($d) => trim($d))->first(fn ($d) => str_starts_with($d, 'script-src '));

        $this->assertStringNotContainsString("'unsafe-inline'", $script);
        $this->assertStringNotContainsString("'unsafe-eval'", $script);
        $this->assertMatchesRegularExpression("/'nonce-[A-Za-z0-9+\\/=]{20,}'/", $script);
        $this->assertStringContainsString("script-src-attr 'none'", $csp);
    }

    public function test_form_action_allows_only_self_and_the_microsoft_sign_in_redirect(): void
    {
        [$r, $csp] = $this->csp();
        $dir = collect(explode(';', $csp))->map(fn ($d) => trim($d))->first(fn ($d) => str_starts_with($d, 'form-action '));

        // "Log in with Microsoft" posts to our route, which redirects to Microsoft; Chromium applies form-action to that redirect.
        $this->assertSame("form-action 'self' https://login.microsoftonline.com", $dir);
    }

    public function test_every_inline_script_in_a_rendered_page_uses_the_request_nonce_and_nonce_changes_per_request(): void
    {
        [$a, $cspA] = $this->csp();
        [$b, $cspB] = $this->csp();
        preg_match("/'nonce-([^']+)'/", $cspA, $na);
        preg_match("/'nonce-([^']+)'/", $cspB, $nb);

        $this->assertNotSame($na[1], $nb[1]);
        $html = $a->getContent();
        preg_match_all('/<script\b([^>]*)>/i', $html, $tags);
        $this->assertNotEmpty($tags[1]);
        foreach ($tags[1] as $attrs) {
            $this->assertStringContainsString('nonce="'.$na[1].'"', $attrs, 'Script tag without the request nonce: <script'.$attrs.'>');
        }
    }

    public function test_views_contain_no_inline_event_handlers_or_unnonced_inline_scripts(): void
    {
        // Unused Jetstream scaffolding (needs Alpine, which no layout that renders it loads, so it is inert already).
        $scaffold = '#^(profile/|teams/|apikeys/api-token-manager|navigation-menu|components/(action-message|modal|banner|switchable-team|confirms-password|dropdown|dialog-modal|confirmation-modal))#';

        $problems = [];
        foreach (File::allFiles(resource_path('views')) as $file) {
            $name = str_replace('\\', '/', $file->getRelativePathname());
            if ($name === 'welcome.blade.php') {
                continue;   // stock Laravel page, not routed
            }
            $src = $file->getContents();
            if (preg_match('/\son(click|change|submit|input|load|error|keyup|keydown|focus|blur|mouse\w+)\s*=/i', $src)) {
                $problems[] = "$name: inline event handler (use data-click / data-confirm, see resources/js/dd-csp-bindings.js)";
            }
            if (preg_match('/<script(?![^>]*\bsrc=)(?![^>]*@nonce)(?![^>]*application\/json)[^>]*>/i', $src)) {
                $problems[] = "$name: inline <script> without @nonce";
            }
            if (! preg_match($scaffold, $name) && preg_match('/\sx-(data|on:|show|model|init|bind)\b/', $src)) {
                $problems[] = "$name: Alpine expressions need unsafe-eval";
            }
        }

        $this->assertSame([], $problems);
    }
}
