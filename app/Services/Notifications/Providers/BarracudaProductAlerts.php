<?php

namespace App\Services\Notifications\Providers;

use App\Models\BarracudaProductType;
use App\Services\Notifications\AlertProvider;
use App\Support\Integrations\Integrations;
use Illuminate\Support\Facades\Schema;

/**
 * Administrators are told about every Barracuda product code the sync found that is not reviewed yet. The alert is a
 * condition, so it stays until the row is saved in Settings > BarracudaONE > Products (which sets reviewed_at) or deleted,
 * and a re-sync never creates a second one for the same code.
 */
class BarracudaProductAlerts implements AlertProvider
{
    public function alerts(): array
    {
        if (! Integrations::enabled(Integrations::BARRACUDA) || ! Schema::hasTable('barracuda_product_types')) {
            return [];
        }

        $url = route('admin.settings.area', ['area' => 'barracuda', 'tab' => 'products']);

        return BarracudaProductType::query()
            ->where('source', BarracudaProductType::DISCOVERED)->whereNull('reviewed_at')
            ->orderBy('created_at')->limit(20)->get()
            ->map(fn (BarracudaProductType $t) => [
                'key' => 'barracuda-product:'.$t->code,
                'severity' => 'warning',
                'title' => 'New Barracuda product code '.$t->code,
                'text' => "New Barracuda product code {$t->code} found - review in Settings > BarracudaONE > Products.",
                'url' => $url,
                'at' => $t->created_at?->toIso8601String(),
            ])->all();
    }
}
