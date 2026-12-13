<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use App\Support\Branding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class LoginBackgroundBrandingTest extends TestCase
{
    use RefreshDatabase;

    private function save(array $data)
    {
        Role::findOrCreate('Administrator', 'web');
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $this->actingAs($u)->post(route('admin.settings.update'), $data);
    }

    public function test_login_background_saves_and_is_validated_as_hex(): void
    {
        $this->save(['branding' => ['login_bg' => '#112233', 'login_bg2' => '#445566']])->assertSessionHasNoErrors();
        $this->assertSame('#112233', Setting::get('branding')['login_bg']);
        $this->assertSame('#445566', Setting::get('branding')['login_bg2']);

        foreach (['red', '#12345', 'url(x)', '#112233;}</style>'] as $bad) {
            $this->save(['branding' => ['login_bg' => $bad]])->assertSessionHasErrors('branding.login_bg');
            $this->save(['branding' => ['login_bg2' => $bad]])->assertSessionHasErrors('branding.login_bg2');
        }
        $this->assertSame('#112233', Setting::get('branding')['login_bg']);
    }

    public function test_blank_values_clear_the_background(): void
    {
        $this->save(['branding' => ['login_bg' => '#112233']]);
        $this->save(['branding' => ['login_bg' => '', 'login_bg2' => '']])->assertSessionHasNoErrors();
        $this->assertNull(Branding::loginBackground());
    }

    public function test_unset_keeps_the_current_look_and_theme_script(): void
    {
        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('bg-canvas', $html);
        $this->assertStringContainsString('prefers-color-scheme', $html);
        $this->assertStringNotContainsString('dd-login-branded', $html);
    }

    public function test_dark_background_renders_light_text_and_ignores_the_dark_preference(): void
    {
        Setting::put('branding', ['login_bg' => '#101828']);

        $html = $this->get('/login')->assertOk()->getContent();

        $this->assertStringContainsString('background-color:#101828', $html);
        $this->assertStringContainsString('dd-login-on-dark', $html);
        $this->assertStringContainsString('color:#ffffff', $html);
        $this->assertStringNotContainsString('prefers-color-scheme', $html);
        $this->assertStringNotContainsString("classList.add('dark')", $html);
        $this->assertStringNotContainsString('bg-canvas', $html);
    }

    public function test_light_background_picks_dark_text_and_gradient_checks_both_colours(): void
    {
        Setting::put('branding', ['login_bg' => '#f5f6f8']);
        $this->assertSame('light', Branding::loginBackground()['tone']);
        $this->assertSame('#111827', Branding::loginBackground()['text']);

        Setting::put('branding', ['login_bg' => '#101828', 'login_bg2' => '#1d4ed8']);
        $bg = Branding::loginBackground();
        $this->assertSame('dark', $bg['tone']);
        $this->assertStringContainsString('linear-gradient(160deg,#101828,#1d4ed8)', $bg['css']);
        foreach ([$bg['bg'], $bg['bg2']] as $c) {
            $this->assertGreaterThanOrEqual(4.5, Branding::contrast($bg['text'], $c));
        }
    }

    public function test_other_guest_pages_use_the_same_background(): void
    {
        Setting::put('branding', ['login_bg' => '#101828']);

        foreach (['/forgot-password'] as $url) {
            $this->get($url)->assertOk()->assertSee('dd-login-on-dark', false)->assertSee('background-color:#101828', false);
        }
    }

    public function test_settings_page_shows_the_login_background_section(): void
    {
        Role::findOrCreate('Administrator', 'web');
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        $this->actingAs($u)->get('/admin/settings/branding')->assertOk()
            ->assertSee('Login page background')->assertSee('branding[login_bg]', false);
    }
}
