<?php

namespace App\Policies;

use App\Models\Client;
use App\Models\M365Subscription;
use App\Models\User;

/**
 * Access to Microsoft 365 licence data. Staff (Administrator / Technician) see every client. Every other user needs
 * the m365.view permission AND an assignment to the client whose tenant the data belongs to (same rule as
 * InternetServicePolicy / DomainPolicy). Billing is never reachable through this policy: it is staff routes only,
 * behind m365.billing.
 */
class M365SubscriptionPolicy
{
    public function viewAny(User $user): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        return $user->can('m365.view') && $this->tenantClients($user)->exists();
    }

    public function view(User $user, M365Subscription $subscription): bool
    {
        return $this->viewClient($user, $subscription->client_id);
    }

    /** @param Client|int $client */
    public function viewClient(User $user, Client|int $client): bool
    {
        if ($user->isStaff()) {
            return true;
        }

        $id = $client instanceof Client ? $client->id : $client;

        return $user->can('m365.view') && $this->tenantClients($user)->where('clients.id', $id)->exists();
    }

    /** The user's assigned clients that have a Microsoft tenant mapped. */
    private function tenantClients(User $user)
    {
        return $user->clients()->whereNotNull('clients.microsoft_tenant_id')->where('clients.microsoft_tenant_id', '!=', '');
    }
}
