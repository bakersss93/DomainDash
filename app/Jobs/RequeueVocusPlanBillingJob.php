<?php

namespace App\Jobs;

use App\Models\InternetService;
use App\Services\Sync\SyncDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** After plans change their HaloPSA item: queue the billing push of every service on those plans (in the background). */
class RequeueVocusPlanBillingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 240;

    /** @param array<int,int> $planIds */
    public function __construct(public array $planIds)
    {
        $this->onQueue(config('integrations.sync.queue'));
    }

    public function handle(SyncDispatcher $dispatcher): void
    {
        InternetService::whereIn('vocus_plan_id', $this->planIds)->whereNotNull('client_id')->orderBy('id')
            ->chunkById(200, function ($services) use ($dispatcher) {
                foreach ($services as $service) {
                    $dispatcher->queueInternetServiceBilling($service);
                }
            });
    }
}
