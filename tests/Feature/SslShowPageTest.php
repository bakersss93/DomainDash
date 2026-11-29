<?php

namespace Tests\Feature;

use App\Models\SslCertificate;
use App\Models\User;
use App\Services\Synergy\SynergyWholesaleClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SslShowPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_ssl_show_page_renders_its_layout_with_the_registrar_client_mocked(): void
    {
        Role::findOrCreate('Administrator', 'web');
        $admin = User::factory()->create([
            'two_factor_secret' => encrypt('SECRET'),
            'two_factor_confirmed_at' => now(),
        ]);
        $admin->assignRole('Administrator');

        $ssl = SslCertificate::create([
            'cert_id' => '4242', 'common_name' => 'example.com.au', 'product_name' => 'Standard SSL',
            'start_date' => now()->subMonth(), 'expire_date' => now()->addMonths(11), 'status' => 'issued',
        ]);

        $this->mock(SynergyWholesaleClient::class, function ($mock) {
            $mock->shouldReceive('getSSLCertSimpleStatus')->once()->andReturn(['status' => 'OK', 'certStatus' => 'Issued', 'productYears' => 1]);
            $mock->shouldReceive('getCsrForCertificate')->once()->andReturn('-----BEGIN CERTIFICATE REQUEST-----');
            $mock->shouldReceive('decodeSSLCsr')->once()->andReturn(['status' => 'OK', 'commonName' => 'example.com.au', 'country' => 'AU']);
        });

        $response = $this->actingAs($admin)->get(route('admin.services.ssl.show', $ssl));

        $response->assertOk();
        $response->assertSee('example.com.au');
        $response->assertSee('dd-grid-2', false);
        $response->assertSee('Cert Status');
    }
}
