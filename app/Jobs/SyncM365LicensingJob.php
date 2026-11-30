<?php

namespace App\Jobs;

use App\Jobs\Concerns\TracksSyncRun;
use App\Models\Client;
use App\Services\Microsoft\Licensing\LicensingException;
use App\Services\Microsoft\Licensing\M365Billing;
use App\Services\Microsoft\Licensing\M365Sync;
use App\Services\Microsoft\Partner\PartnerSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Reads Microsoft 365 licence packages and licensed users of the mapped client tenants (Services > Microsoft 365). */
class SyncM365LicensingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TracksSyncRun;

    public const PROVIDER = 'microsoft_365';
    public const SCOPE = 'licences';

    public int $timeout = 900;

    public function __construct(?int $runId = null, private readonly ?int $clientId = null, private readonly bool $automated = false)
    {
        $this->runId = $runId;
        $this->onQueue(config('integrations.sync.queue'));
    }

    public function uniqueId(): string
    {
        return 'microsoft-365-licences'.($this->clientId ? '-'.$this->clientId : '');
    }

    public function middleware(): array
    {
        return $this->syncMiddleware(null);
    }

    public function handle(M365Sync $sync, M365Billing $billing): void
    {
        $run = $this->syncRun(self::PROVIDER, self::SCOPE, $this->clientId)->markRunning();
        if (\App\Support\Integrations\Integrations::skipIfDisabled('microsoft_partner', $run, class_basename(static::class))) {
            return;
        }


        if (! PartnerSettings::configured()) {
            $run->skip('The Microsoft partner connection is not configured. Set it up in Settings > Microsoft Partner.');

            return;
        }

        try {
            $client = $this->clientId ? Client::find($this->clientId) : null;
            $stats = $sync->run($client, $this->automated);
            $run->forceFill(['total' => $stats['total'], 'done' => $stats['ok'], 'failed' => $stats['failed'], 'skipped' => $stats['skipped']])->save();

            // Billed quantities come from HaloPSA; a problem there never fails the licence sync.
            $billing->refreshAllQuietly($client);

            $run->finish($stats['failed'] > 0
                ? "{$stats['failed']} of {$stats['total']} tenants could not be read. Open Services > Microsoft 365 for the reason per client."
                : null);
        } catch (LicensingException $e) {
            $run->fail($e->getMessage());
        } catch (\Throwable $e) {
            $this->handleFailure($run, $e);
        }
    }
}
