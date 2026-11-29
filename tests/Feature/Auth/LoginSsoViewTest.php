<?php

namespace Tests\Feature\Auth;

use App\Models\Setting;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Tests\Feature\Sso\SsoTestCase;

/** The single-sign-on views of the login page: one primary action, no duplicate "Log in" button. */
class LoginSsoViewTest extends SsoTestCase
{
    private function page(): string
    {
        $this->staffConnection();
        $u = User::factory()->create(['email' => 'tina@contoso.com', 'sso_enabled' => true]);
        $u->assignRole('Technician');
        $this->post(route('login.identify'), ['email' => 'tina@contoso.com'])->assertRedirect(route('login'));

        return $this->get(route('login'))->assertOk()->getContent();
    }

    /** @return list<string> ids of the submit buttons a browser would use (not disabled) */
    private function enabledSubmitButtons(string $html): array
    {
        $dom = new DOMDocument();
        @$dom->loadHTML($html);
        $ids = [];
        foreach ((new DOMXPath($dom))->query('//form[@id="loginForm"]//button[@type="submit" and not(@disabled)]') as $b) {
            $ids[] = $b->getAttribute('id');
        }

        return $ids;
    }

    public function test_sso_only_view_has_one_primary_button_and_no_forgot_password(): void
    {
        Setting::put('sso', ['staff_login' => 'microsoft_only']);
        $html = $this->page();

        $this->assertStringContainsString('data-state="sso"', $html);
        $this->assertSame(['btnMicrosoft'], $this->enabledSubmitButtons($html), 'Log in with Microsoft is the only enabled submit button');
        $this->assertStringNotContainsString('btnLoginSso', $html, 'the duplicate green Log in button is gone');
        $this->assertStringContainsString('ui-btn ui-btn--primary ui-btn--block dd-sso-primary', $html);
        $this->assertStringContainsString('Keep me logged in', $html);
        // No stand-alone "Forgot password?" under the SSO button (only the password step carries one, hidden in this state).
        $this->assertDoesNotMatchRegularExpression('/data-v="sso sso-both"[^>]*>\s*<a[^>]*password\.request|<div class="mt-4 text-center" data-v="sso sso-both">/', $html);
    }

    public function test_sso_both_view_offers_microsoft_and_use_password_instead(): void
    {
        $html = $this->page();

        $this->assertStringContainsString('data-state="sso-both"', $html);
        $this->assertSame(['btnMicrosoft'], $this->enabledSubmitButtons($html));
        $this->assertStringContainsString('Use password instead', $html);
        $this->assertStringContainsString('Log in with Microsoft', $html);
    }

    public function test_enter_submits_single_sign_on_in_both_sso_views(): void
    {
        $html = $this->page();

        // Without JavaScript the browser's Enter uses the first enabled submit button: it posts to the SSO action.
        $this->assertSame('btnMicrosoft', $this->enabledSubmitButtons($html)[0]);
        $this->assertMatchesRegularExpression('/id="btnMicrosoft"[^>]*formaction="'.preg_quote(route('login.sso'), '/').'"/', $html);
        // With JavaScript Enter clicks the same button.
        $this->assertStringContainsString("sso: 'btnMicrosoft', 'sso-both': 'btnMicrosoft'", $html);
    }

    public function test_password_state_is_unchanged_for_unknown_emails(): void
    {
        $this->staffConnection();
        $this->post(route('login.identify'), ['email' => 'nobody@contoso.com']);
        $html = $this->get(route('login'))->getContent();

        $this->assertStringContainsString('data-state="password"', $html);
        $this->assertSame(['btnLoginPw'], $this->enabledSubmitButtons($html));
        $this->assertStringContainsString('Forgot password?', $html);
    }
}
