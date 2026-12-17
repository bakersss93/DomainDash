<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaAccount;
use App\Models\BarracudaAlert;
use App\Models\BarracudaEgdAccount;
use App\Models\BarracudaProduct;
use App\Models\BarracudaReport;
use App\Models\Client;
use App\Models\Setting;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mirrors Barracuda into the database. Run order: child accounts (BarracudaONE), then for every account mapped to a
 * client: product state, open alerts, Value / AI risk reports. A problem in one account is recorded on that account
 * and never stops the others. The optional Email Gateway Defense API is read afterwards and never fails the run.
 */
class BarracudaSync
{
    public const STATE_KEY = 'barracuda_sync_state';

    public function __construct(private readonly BarracudaClient $api, private readonly EgdClient $egd)
    {
    }

    /**
     * @return array{total:int,ok:int,failed:int,skipped:int,accounts:int,egd:?string}
     *
     * @throws BarracudaException when the account list itself cannot be read (credentials, permission, network)
     */
    public function run(?Client $only = null, bool $automated = false): array
    {
        $ctx = ['function' => 'barracuda-sync', 'automated' => $automated, 'client_id' => $only?->id];
        AuditLogger::logSystem('barracuda.sync.started', 'Barracuda sync started.', $ctx);

        try {
            $listed = $only ? null : $this->syncAccountList();
        } catch (BarracudaException $e) {
            AuditLogger::logSystem('barracuda.sync.failed', 'Barracuda sync failed.', $ctx, ['new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()]]);

            throw $e;
        }

        $query = BarracudaAccount::query()->whereNotNull('client_id')->orderBy('id');
        if ($only) {
            $query->where('client_id', $only->id);
        }

        $stats = ['total' => 0, 'ok' => 0, 'failed' => 0, 'skipped' => 0, 'accounts' => $listed ?? BarracudaAccount::query()->count(), 'egd' => null];
        foreach ($query->get() as $account) {
            $stats['total']++;
            $stats[$this->syncAccount($account)]++;
        }

        $stats['egd'] = BarracudaSettings::egdConfigured() ? $this->syncEgd($only) : null;

        AuditLogger::logSystem('barracuda.sync.completed', "Barracuda sync completed ({$stats['ok']} of {$stats['total']} mapped accounts).", $ctx, ['new_values' => $stats]);

        return $stats;
    }

    /** Upsert the child accounts. Mappings survive an account dropping out of the list (it is flagged, not deleted). */
    public function syncAccountList(): int
    {
        $accounts = $this->api->childAccounts();
        $seen = [];

        DB::transaction(function () use ($accounts, &$seen) {
            BarracudaAccount::query()->update(['listed' => false]);
            $now = now();
            $rows = [];
            foreach ($accounts as $a) {
                $seen[] = $a['id'];
                $rows[$a['id']] = ['account_id' => $a['id'], 'name' => $a['name'], 'listed' => true, 'created_at' => $now, 'updated_at' => $now];
            }
            // One statement per chunk; mapping columns (client_id etc.) are untouched because only name/listed are updated.
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                BarracudaAccount::query()->upsert($chunk, ['account_id'], ['name', 'listed', 'updated_at']);
            }
        });

        return count($seen);
    }

    /** @return 'ok'|'failed'|'skipped' */
    public function syncAccount(BarracudaAccount $account): string
    {
        $account->last_attempt_at = now();
        try {
            $products = $this->api->productState($account->account_id);
            $alerts = $this->api->alerts($account->account_id, 'LAST_30_DAYS');
            $reports = [];
            foreach (BarracudaClient::REPORTS as $report) {
                try {
                    $reports[$report] = $this->api->reportData($account->account_id, $report, 'LAST_30_DAYS');
                } catch (BarracudaException $e) {
                    // Only a report that is genuinely unavailable for this account (404/403, e.g. no AI risk report) is not a
                    // sync failure. A 400, 5xx or throttle fails the account, so a stored report is never deleted by an error.
                    if (! in_array($e->reason, ['not_found', 'forbidden'], true)) {
                        throw $e;
                    }
                    $reports[$report] = null;
                }
            }
            $this->store($account, $products, $alerts, $reports);
            $this->syncBackupTotals($account, $reports['ValueReport']['widgets'] ?? null);
            $account->forceFill(['last_success_at' => now(), 'last_error_reason' => null, 'last_error' => null])->save();

            return 'ok';
        } catch (BarracudaException $e) {
            $this->recordError($account, $e->reason, $e->getMessage());
            AuditLogger::logSystem('barracuda.sync.account_failed', "Barracuda sync failed for account {$account->account_id}.", ['function' => 'barracuda-sync', 'client_id' => $account->client_id], [
                'new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()],
            ]);

            return 'failed';
        } catch (Throwable $e) {
            report($e);
            $this->recordError($account, 'unexpected', 'Unexpected error ('.class_basename($e).').');

            return 'failed';
        }
    }

    /**
     * Per-platform backup totals for the last 7, 30 and 90 days. The 30 day figures come from the report already read; the
     * other two windows are extra calls whose failure only leaves the previous figures in place (it never fails the account).
     */
    private function syncBackupTotals(BarracudaAccount $account, ?array $widgets30): void
    {
        if ($widgets30 !== null) {
            BackupTotals::save($account, 'LAST_30_DAYS', $widgets30);
        }
        foreach (['LAST_7_DAYS', 'LAST_90_DAYS'] as $range) {
            try {
                BackupTotals::save($account, $range, $this->api->reportData($account->account_id, 'ValueReport', $range)['widgets']);
            } catch (BarracudaException) {
                // keep what we had; the next sync tries again
            }
        }
    }

    private function recordError(BarracudaAccount $account, string $reason, string $message): void
    {
        $account->forceFill(['last_error_reason' => mb_substr($reason, 0, 40), 'last_error' => mb_substr($message, 0, 500)])->save();
    }

    private function store(BarracudaAccount $account, array $products, array $alerts, array $reports): void
    {
        $now = now();
        DB::transaction(function () use ($account, $products, $alerts, $reports, $now) {
            $types = app(BarracudaProductTypes::class);
            $rows = [];
            foreach ($products as $p) {
                $types->discover((string) $p['product'], $p['category']);   // unknown code: row flagged New + admin notification
                $rows[$p['product']] = [
                    'barracuda_account_id' => $account->id, 'product' => $p['product'], 'category' => $p['category'], 'state' => $p['state'],
                    'is_trial' => $p['is_trial'], 'serial' => $p['serial'], 'last_updated' => $p['last_updated'], 'synced_at' => $now,
                    'created_at' => $now, 'updated_at' => $now,
                ];
            }
            // Upsert on (account, product) keeps row ids stable; products the API no longer returns are removed.
            BarracudaProduct::query()->where('barracuda_account_id', $account->id)->whereNotIn('product', array_keys($rows))->delete();
            if ($rows) {
                BarracudaProduct::query()->upsert(array_values($rows), ['barracuda_account_id', 'product'], ['category', 'state', 'is_trial', 'serial', 'last_updated', 'synced_at', 'updated_at']);
            }

            BarracudaAlert::query()->where('barracuda_account_id', $account->id)->delete();
            foreach (array_chunk($alerts, 200) as $chunk) {
                BarracudaAlert::query()->insert(array_map(fn ($a) => [
                    'barracuda_account_id' => $account->id, 'alert_time' => $a['time'], 'type' => $a['type'], 'severity' => $a['severity'],
                    'category' => $a['category'], 'status' => $a['status'], 'description' => $a['description'], 'source' => $a['source'],
                    'link' => $a['link'], 'synced_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }

            foreach ($reports as $name => $r) {
                if ($r === null) {
                    BarracudaReport::query()->where('barracuda_account_id', $account->id)->where('report', $name)->delete();
                    continue;
                }
                BarracudaReport::query()->updateOrCreate(
                    ['barracuda_account_id' => $account->id, 'report' => $name],
                    ['date_range' => 'LAST_30_DAYS', 'title' => $r['title'], 'widgets' => $this->capWidgets($r['widgets']), 'synced_at' => $now],
                );
            }
        });
    }

    /** Keep stored widget data bounded (the JSON column is shown to staff and customers). */
    private function capWidgets(array $widgets): array
    {
        $out = [];
        $size = 0;
        foreach (array_slice($widgets, 0, 60) as $w) {
            $size += strlen((string) json_encode($w));
            if ($size > 400000) {
                break;
            }
            $out[] = $w;
        }

        return $out;
    }

    /** Email Gateway Defense API: accounts, then domains and statistics for the accounts that belong to a client. Returns an error text or null. */
    public function syncEgd(?Client $only = null): ?string
    {
        try {
            $accounts = $this->egd->accounts();
        } catch (BarracudaException $e) {
            $this->egdState($e->getMessage());
            AuditLogger::logSystem('barracuda.egd.sync_failed', 'Email Gateway Defense API sync failed.', ['function' => 'barracuda-egd-sync'], ['new_values' => ['reason' => $e->reason, 'error' => $e->getMessage()]]);

            return $e->getMessage();
        }

        DB::transaction(function () use ($accounts) {
            BarracudaEgdAccount::query()->update(['listed' => false]);
            $now = now();
            $rows = [];
            foreach ($accounts as $a) {
                $rows[$a['id']] = ['account_id' => $a['id'], 'name' => $a['name'], 'region' => $a['region'], 'status' => $a['status'], 'listed' => true, 'created_at' => $now, 'updated_at' => $now];
            }
            foreach (array_chunk(array_values($rows), 200) as $chunk) {
                BarracudaEgdAccount::query()->upsert($chunk, ['account_id'], ['name', 'region', 'status', 'listed', 'updated_at']);
            }
        });

        $oneIds = BarracudaAccount::query()->whereNotNull('client_id')
            ->when($only, fn ($q) => $q->where('client_id', $only->id))->pluck('account_id')->all();

        $targets = BarracudaEgdAccount::query()
            ->where(fn ($q) => $q->whereNotNull('client_id')->orWhereIn('account_id', $oneIds))
            ->when($only, fn ($q) => $q->where(fn ($w) => $w->where('client_id', $only->id)->orWhereIn('account_id', $oneIds)))
            ->get();

        $failed = 0;
        foreach ($targets as $egd) {
            $egd->last_attempt_at = now();
            try {
                $domains = $this->egd->domains($egd->account_id);
                $stats = EgdStatistics::reduce($this->egd->statistics($egd->account_id, '24h', 30));
                $egd->forceFill(['domains' => $domains, 'statistics' => $stats, 'last_success_at' => now(), 'last_error' => null])->save();
                EgdHistory::record($egd, $stats);
            } catch (BarracudaException $e) {
                $failed++;
                $egd->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            } catch (Throwable $e) {
                report($e);
                $failed++;
                $egd->forceFill(['last_error' => 'Unexpected error ('.class_basename($e).').'])->save();
            }
        }

        $msg = $failed > 0 ? "Email Gateway Defense API: {$failed} of {$targets->count()} accounts could not be read." : null;
        $this->egdState($msg);

        return $msg;
    }

    private function egdState(?string $error): void
    {
        Setting::put(self::STATE_KEY, ['egd_error' => $error ? mb_substr($error, 0, 500) : null, 'egd_at' => now()->toIso8601String()]);
    }
}
