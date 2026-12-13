<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Blade escapes every {{ }} and every component attribute once. Writing an HTML entity (&quot;, &amp; ...) inside
 * an attribute or an echoed string therefore shows up on screen as literal "&quot;". Use plain characters.
 */
class HtmlEntityEscapingTest extends TestCase
{
    use RefreshDatabase;

    private const DOUBLE_ESCAPED = ['&amp;quot;', '&amp;amp;', '&amp;#039;', '&amp;#39;', '&amp;lt;', '&amp;gt;', '&amp;mdash;', '&amp;rsquo;', '&amp;nbsp;', '&amp;hellip;'];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(fn (HttpRequest $r) => Http::response([], 200));
        $this->seed(RolePermissionSeeder::class);
    }

    private function assertClean(string $html, string $where): void
    {
        foreach (self::DOUBLE_ESCAPED as $needle) {
            $this->assertStringNotContainsString($needle, $html, "Double-escaped entity {$needle} in {$where}");
        }
    }

    public function test_ui_field_escapes_plain_quotes_once(): void
    {
        $html = Blade::render('<x-ui.field label="Name" name="name" help="e.g. \'Staff\' & &quot;x&quot;" />');

        $this->assertStringContainsString('&amp;quot;x&amp;quot;', $html, 'sanity: an entity written in an attribute IS escaped again');

        $ok = Blade::render('<x-ui.field label="Name" name="name" :help="$help" />', ['help' => 'Shown to admins only, e.g. “Staff sign-in” & more.']);
        $this->assertStringContainsString('“Staff sign-in” &amp; more.', $ok);
        $this->assertClean($ok, 'x-ui.field');
    }

    public function test_main_admin_pages_render_without_double_escaped_entities(): void
    {
        $admin = User::factory()->create(['two_factor_secret' => encrypt('SECRET'), 'two_factor_confirmed_at' => now()]);
        $admin->assignRole('Administrator');
        $this->actingAs($admin);

        $urls = ['admin.sso.index', 'admin.sso.create'];
        foreach (Route::getRoutes()->getRoutesByMethod()['GET'] ?? [] as $route) {
            $name = (string) $route->getName();
            if ($route->parameterNames() === [] && preg_match('#^(admin|dashboard|support|help|profile|settings|domains|clients|tickets)#', $route->uri())
                && ! preg_match('#export|download|logout|stream|poll|json|csv|\.#', $route->uri())) {
                $urls[] = '/'.ltrim($route->uri(), '/');
            }
        }
        foreach (['general', 'halopsa', 'it-glue', 'synergy-wholesale', 'microsoft-partner', 'vocus', 'branding', 'notifications', 'security'] as $area) {
            $urls[] = '/admin/settings/'.$area;
        }

        $checked = 0;
        foreach (array_unique($urls) as $url) {
            $target = str_contains($url, '/') ? $url : route($url);
            $response = $this->get($target);
            if ($response->getStatusCode() === 200) {
                $this->assertClean($response->getContent(), $target);
                $checked++;
            }
        }

        $this->assertGreaterThan(10, $checked, 'expected to render a meaningful number of pages');
    }
}
