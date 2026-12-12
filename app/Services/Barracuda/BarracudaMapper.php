<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaBillingLink;
use App\Models\BarracudaEgdAccount;
use App\Models\Client;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Confirm / change / clear the mapping of a Barracuda account (BarracudaONE or Email Gateway Defense) to a DomainDash
 * client. One account belongs to one client and a client has one account of each kind (unique client_id columns).
 * A change frees the previous holder first and is audited (barracuda.mapping.*); a client that loses its account also
 * loses its HaloPSA billing links.
 */
class BarracudaMapper
{
    public function map(BarracudaAccount|BarracudaEgdAccount $account, Client $client): void
    {
        DB::transaction(function () use ($account, $client) {
            $class = $account::class;
            $client = Client::query()->lockForUpdate()->findOrFail($client->id);
            $account = $class::query()->lockForUpdate()->findOrFail($account->id);

            if ((int) $account->client_id === (int) $client->id) {
                return;
            }

            // The client's previous account of this kind, and the account's previous client, are released first.
            $class::query()->where('client_id', $client->id)->where('id', '!=', $account->id)->get()
                ->each(fn ($other) => $this->apply($other, null, 'barracuda.mapping.cleared', "Barracuda account {$other->name} unmapped (client changed)"));
            $previous = $account->client_id;

            $this->apply($account, $client->id, 'barracuda.mapping.confirmed', "Barracuda account {$account->name} mapped to {$client->business_name}", $previous);
        });
    }

    public function clear(BarracudaAccount|BarracudaEgdAccount $account): bool
    {
        if ($account->client_id === null) {
            return false;
        }
        DB::transaction(fn () => $this->apply($account, null, 'barracuda.mapping.cleared', "Barracuda account {$account->name} unmapped", $account->client_id));

        return true;
    }

    private function apply(BarracudaAccount|BarracudaEgdAccount $account, ?int $clientId, string $action, string $description, ?int $previousClient = null): void
    {
        $previousClient ??= $account->client_id;
        $account->forceFill(['client_id' => $clientId])->save();

        if ($previousClient !== null && $previousClient !== $clientId && $account instanceof BarracudaAccount) {
            BarracudaBillingLink::query()->where('client_id', $previousClient)->delete();
        }

        AuditLogger::logSystem($action, $description, ['function' => 'barracuda-mapping', 'automated' => false], [
            'new_values' => [
                'kind' => $account instanceof BarracudaEgdAccount ? 'email_gateway_defense' : 'barracuda_one',
                'account_id' => $account->account_id,
                'old_client_id' => $previousClient,
                'new_client_id' => $clientId,
            ],
        ]);
    }
}
