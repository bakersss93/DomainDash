<?php

namespace App\Jobs;

use App\Jobs\Concerns\TracksSyncRun;
use App\Models\Client;
use App\Services\Barracuda\BarracudaBilling;
use App\Services\Barracuda\BarracudaException;
use App\Services\Barracuda\BarracudaSettings;
use App\Services\Barracuda\BarracudaSync;
use App\Support\Integrations\Integrations;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Mirrors Barracuda child accounts, product state, alerts and reports of the mapped clients (Settings > BarracudaONE). */
class SyncBarracudaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, TracksSyncRun;

    public const PROVIDER = 'barracuda';
    public const SCOPE = 'accounts';

    public int $timeout = 900;

    public function __construct(?int $runId = null, private readonly ?int $clientId = null, private readonly bool $automated = false)
    {
        $this->runId = $runId;
        $this->onQueue(config('integrations.sync.queue'));
    }

    public function uniqueId(): string
    {
        return 'barracuda-accounts'.($this->clientId ? '-'.$this->clientId : '');
    }

    public function middleware(): array
    {
        return $this->syncMiddleware(null);
    }

    public function handle(BarracudaSync $sync, BarracudaBilling $billing): void
    {
        $run = $this->syncRun(self::PROVIDER, self::SCOPE, $this->clientId)->markRunning();
        if (Integrations::skipIfDisabled(Integrations::BARRACUDA, $run, class_basename(static::class))) {
            return;
        }

        if (! BarracudaSettings::configured()) {
            $run->skip('The Barracuda connection is not configured. Set it up in Settings > BarracudaONE.');

            return;
        }

        try {
            $client = $this->clientId ? Client::find($this->clientId) : null;
            $stats = $sync->run($client, $this->automated);
            $run->forceFill(['total' => $stats['total'], 'done' => $stats['ok'], 'failed' => $stats['failed']])->save();

            // Billed lines come from HaloPSA; a problem there never fails the Barracuda sync.
            $billing->refreshAllQuietly($client);

            $notes = array_filter([
                $stats['failed'] > 0 ? "{$stats['failed']} of {$stats['total']} accounts could not be read. Open Services > Barracuda for the reason per client." : null,
                $stats['egd'],
            ]);
            $run->finish($notes === [] ? null : implode(' ', $notes));
        } catch (BarracudaException $e) {
            // Credential / permission problems are not retried: the message is already operator-safe.
            $run->fail($e->getMessage());
        } catch (\Throwable $e) {
            $this->handleFailure($run, $e);
        }
    }
}
