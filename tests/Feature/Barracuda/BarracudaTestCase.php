<?php

namespace Tests\Feature\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaAlert;
use App\Models\BarracudaProduct;
use App\Models\BarracudaReport;
use App\Models\Client;
use App\Models\Setting;
use App\Models\User;
use App\Services\Barracuda\BarracudaSettings;
use App\Support\Integrations\Integrations;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\FakeCredential;
use Tests\TestCase;

/** Shared fixtures: roles, a configured connection, two clients with accounts and faked Barracuda / Halo endpoints. */
abstract class BarracudaTestCase extends TestCase
{
    use RefreshDatabase;

    protected const BASE = 'data.barracudanetworks.com/b1';
    protected string $secret;
    protected Client $clientA;
    protected Client $clientB;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(RolePermissionSeeder::class);
        Cache::flush();

        $this->secret = FakeCredential::secret('barracuda');
        Setting::put(BarracudaSettings::KEY, ['client_id' => 'client-id-1', 'client_secret' => $this->secret, 'parent_account_id' => '999']);
        Integrations::set('barracuda', true);

        $this->clientA = Client::create(['business_name' => 'Acme Pty Ltd', 'halopsa_reference' => '101']);
        $this->clientB = Client::create(['business_name' => 'Beta Co', 'halopsa_reference' => '202']);
    }

    protected function admin(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Administrator');

        return $u;
    }

    protected function technician(): User
    {
        $u = User::factory()->create(['two_factor_secret' => encrypt('S'), 'two_factor_confirmed_at' => now()]);
        $u->assignRole('Technician');

        return $u;
    }

    protected function customer(Client $client, array $extra = []): User
    {
        $u = User::factory()->create();
        $u->assignRole('Customer');
        $u->clients()->attach($client->id);
        foreach ($extra as $p) {
            $u->givePermissionTo($p);
        }

        return $u;
    }

    /** A mapped account with a product, an alert and a report. */
    protected function account(Client $client, string $id, string $name, array $over = []): BarracudaAccount
    {
        $a = BarracudaAccount::create(['account_id' => $id, 'name' => $name, 'client_id' => $client->id, 'last_success_at' => now()] + $over);
        BarracudaProduct::create(['barracuda_account_id' => $a->id, 'product' => 'EGD', 'category' => 'EmailProtection', 'state' => 'Healthy', 'is_trial' => false, 'serial' => 'SN-'.$id, 'synced_at' => now()]);
        BarracudaAlert::create(['barracuda_account_id' => $a->id, 'alert_time' => now()->subHours(2), 'severity' => 'High', 'type' => 'Threat', 'description' => 'Alert for '.$name, 'source' => 'Source '.$name, 'link' => 'https://app.barracudanetworks.com/alert/'.$id, 'synced_at' => now()]);
        BarracudaReport::create(['barracuda_account_id' => $a->id, 'report' => 'ValueReport', 'date_range' => 'LAST_30_DAYS', 'title' => 'Value for '.$name, 'widgets' => [['name' => 'Emails scanned', 'data' => [['count' => 1234]]]], 'synced_at' => now()]);

        return $a;
    }

    protected function token(): array
    {
        return [self::BASE.'/v1/authorization/token' => Http::response(['access_token' => 'tok-abc', 'token_type' => 'Bearer', 'expires_in' => 3600, 'scope' => 'read:barracuda_one'])];
    }

    /** Standard fake of the BarracudaONE API for accounts 1001 (Acme) and 1002 (Beta). */
    protected function fakeApi(array $over = []): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake($over + $this->token() + [
            self::BASE.'/v1/accounts/999/child-accounts' => Http::response([['id' => 1001, 'name' => 'Acme Pty Ltd'], ['id' => 1002, 'name' => null]]),
            self::BASE.'/v1/product-state/*' => Http::response([['bccAccountId' => '1001', 'productName' => 'EGD', 'productCategory' => 'EmailProtection', 'productState' => 'Healthy', 'isTrial' => false, 'serial' => 'S1', 'lastUpdated' => '2026-12-01T10:00:00Z']]),
            self::BASE.'/v1/alerts*' => Http::response(['totalCount' => 1, 'hasNextPage' => false, 'endCursor' => null, 'alerts' => [['alertTime' => '2026-12-10T10:00:00Z', 'alertType' => 'Threat', 'alertSeverity' => 'Critical', 'alertCategory' => 'Execution', 'alertStatus' => 'Open', 'description' => 'Bad thing', 'alertSource' => 'XDR', 'deepLinkUrl' => 'https://app.barracudanetworks.com/a/1']]]),
            self::BASE.'/v1/reports/report-data*' => Http::response(['reportTitle' => 'Value', 'widgetsData' => [['widgetName' => 'Emails scanned', 'data' => [['count' => 10]]]]]),
        ]);
    }

    protected function fakeHalo(?array $lines = null, ?int $invoiceClientId = 101): void
    {
        $lines ??= [['id' => 801, 'item_shortdescription' => 'Email Gateway Defense per mailbox', 'qty_order' => 8, 'unit_price' => 5, 'isinactive' => false], ['id' => 802, 'item_shortdescription' => 'Other', 'qty_order' => 1]];
        Setting::put('halo', ['base_url' => 'https://halo.example.com', 'client_id' => 'cid', 'api_key' => FakeCredential::secret('halo')]);
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::preventStrayRequests();
        Http::fake([
            'halo.example.com/auth/token*' => Http::response(['access_token' => 't', 'expires_in' => 3600]),
            'halo.example.com/api/recurringinvoice/updatelines*' => Http::response([['id' => 801]]),
            'halo.example.com/api/recurringinvoice/700*' => Http::response(['id' => 700, 'lines' => $lines]),
            'halo.example.com/api/recurringinvoice*' => Http::response(['record_count' => 1, 'invoices' => [['id' => 700, 'name' => 'Managed services', 'client_id' => $invoiceClientId, 'contract_ref' => 'MS-1', 'lines' => $lines]]]),
        ]);
        Cache::flush();
    }
}
