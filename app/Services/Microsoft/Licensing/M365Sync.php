<?php

namespace App\Services\Microsoft\Licensing;

use App\Models\Client;
use App\Models\M365BillingLink;
use App\Models\M365Subscription;
use App\Models\M365TenantState;
use App\Models\M365UserLicense;
use App\Services\AuditLogger;
use App\Services\Microsoft\Partner\PartnerSettings;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads licence packages and licensed users of every client that has a Microsoft tenant and stores snapshots
 * (m365_subscriptions, m365_user_licenses). A problem in one tenant (consent missing, no GDAP role, throttling, ...)
 * is recorded on that client's m365_tenant_states row and never stops the other tenants.
 */
class M365Sync
{
    public function __construct(private readonly LicensingGraphClient $graph)
    {
    }

    /**
     * @return array{total:int,ok:int,failed:int,skipped:int}
     *
     * @throws LicensingException when licensing is not authorised at all (nothing can be read)
     */
    public function run(?Client $only = null, bool $automated = false): array
    {
        $ctx = ['function' => 'm365-sync', 'automated' => $automated, 'client_id' => $only?->id];

        if (! LicensingAuth::isAuthorised()) {
            throw new LicensingException('Microsoft 365 licensing is not authorised. A partner administrator must authorise it in Settings > Microsoft Partner > Licensing.', 'not_authorised');
        }

        $this->purgeUnmapped();

        AuditLogger::logSystem('m365.sync.started', 'Microsoft 365 licence sync started.', $ctx);

        $query = Client::query()->whereNotNull('microsoft_tenant_id')->where('microsoft_tenant_id', '!=', '')->orderBy('id');
        if ($only) {
            $query->whereKey($only->id);
        }

        $stats = ['total' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($query->get() as $client) {
            $stats['total']++;
            $result = $this->syncClient($client);
            $stats[$result]++;
        }

        AuditLogger::logSystem('m365.sync.completed', "Microsoft 365 licence sync completed ({$stats['ok']} of {$stats['total']} tenants).", $ctx, ['new_values' => $stats]);

        return $stats;
    }

    /** @return 'ok'|'failed'|'skipped' */
    public function syncClient(Client $client): string
    {
        $tenant = strtolower(trim((string) $client->microsoft_tenant_id));
        if (! PartnerSettings::isGuid($tenant)) {
            return 'skipped';
        }

        $state = M365TenantState::query()->firstOrNew(['client_id' => $client->id]);
        $state->tenant_id = $tenant;
        $state->last_attempt_at = now();

        try {
            $skus = $this->graph->subscribedSkus($tenant);
            $users = $this->graph->licensedUsers($tenant);
            $this->store($client, $tenant, $skus, $users);

            $state->fill([
                'last_error_reason' => null, 'last_error' => null, 'retry_after' => null, 'last_success_at' => now(),
                'consent_checked_at' => now(),
            ]);
            if ($state->consent_status !== M365TenantState::CONSENT_GRANTED) {
                $state->consent_status = M365TenantState::CONSENT_GRANTED;
                $state->consent_granted_at ??= now();
            }
            $state->save();

            return 'ok';
        } catch (LicensingException $e) {
            $this->recordError($state, $e->reason, $e->getMessage(), $e->retryAfter);
            AuditLogger::logSystem('m365.sync.tenant_failed', "Microsoft 365 licence sync failed for {$client->business_name}.", ['function' => 'm365-sync', 'client_id' => $client->id], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage(), 'aadsts' => $e->aadsts],
            ]);

            return 'failed';
        } catch (Throwable $e) {
            report($e);
            $this->recordError($state, 'graph_error', 'Unexpected error ('.class_basename($e).').', null);

            return 'failed';
        }
    }

    private function recordError(M365TenantState $state, string $reason, string $message, ?int $retryAfter): void
    {
        $state->last_error_reason = mb_substr($reason, 0, 40);
        $state->last_error = mb_substr($message, 0, 500);
        $state->retry_after = $retryAfter;
        if ($reason === 'consent_required') {
            $state->consent_status = M365TenantState::CONSENT_MISSING;
            $state->consent_checked_at = now();
        }
        $state->save();
    }

    /** Replace the client's snapshots in one transaction. Only licensed users are kept. */
    private function store(Client $client, string $tenant, array $skus, array $users): void
    {
        $now = now();

        DB::transaction(function () use ($client, $tenant, $skus, $users, $now) {
            $keep = [];
            foreach ($skus as $s) {
                $keep[] = $s['sku_id'];
                M365Subscription::query()->updateOrCreate(
                    ['client_id' => $client->id, 'sku_id' => $s['sku_id']],
                    $s + ['tenant_id' => $tenant, 'friendly_name' => M365ProductNames::name($s['sku_part_number']), 'synced_at' => $now],
                );
            }
            M365Subscription::query()->where('client_id', $client->id)->whereNotIn('sku_id', $keep ?: ['-'])->delete();

            M365UserLicense::query()->where('client_id', $client->id)->delete();
            foreach (array_chunk($users, 200) as $chunk) {
                M365UserLicense::query()->insert(array_map(fn ($u) => [
                    'client_id' => $client->id, 'tenant_id' => $tenant,
                    'user_object_id' => $u['user_object_id'], 'display_name' => $u['display_name'],
                    'user_principal_name' => $u['user_principal_name'], 'account_enabled' => $u['account_enabled'],
                    'sku_ids' => json_encode($u['sku_ids']), 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
        });
    }

    /** Snapshots of clients whose tenant mapping was removed or changed must not be shown any more. */
    public function purgeUnmapped(): void
    {
        foreach (['m365_subscriptions', 'm365_user_licenses', 'm365_tenant_states'] as $table) {
            DB::table($table)->whereNotIn('client_id', function ($q) use ($table) {
                $q->select('id')->from('clients')->whereRaw('lower(clients.microsoft_tenant_id) = '.$table.'.tenant_id');
            })->delete();
        }
        DB::table('m365_billing_links')->whereNotIn('client_id', fn ($q) => $q->select('id')->from('clients')->whereNotNull('microsoft_tenant_id')->where('microsoft_tenant_id', '!=', ''))->delete();
    }

    /** Remove everything stored for one client (mapping cleared or changed). */
    public static function purgeClient(int $clientId): void
    {
        M365Subscription::query()->where('client_id', $clientId)->delete();
        M365UserLicense::query()->where('client_id', $clientId)->delete();
        M365TenantState::query()->where('client_id', $clientId)->delete();
        M365BillingLink::query()->where('client_id', $clientId)->delete();
    }
}
