<?php

namespace App\Services\Vocus;

use App\Models\VocusPlan;
use App\Services\Halo\HaloPsaClient;
use Illuminate\Support\Collection;

/**
 * Links Vocus plans to HaloPSA items and keeps the plan's cost / sell price in step with the item.
 * Item data comes from the list/search endpoint first (GET /api/Item/{id} may be refused for the API agent).
 * The stored values stay on the plan, so order forms and billing keep working while Halo is unreachable.
 */
class VocusPlanHaloLink
{
    public function __construct(private readonly HaloPsaClient $halo)
    {
    }

    /** @return array|null normalised item, or null when Halo does not know it */
    public function resolve(int $itemId, ?string $hint = null): ?array
    {
        return $this->halo->resolveItem($itemId, $hint);
    }

    /** Sell and cost for a plan from a normalised item (recurring items use their recurring prices when set). */
    public static function pricesFor(array $item): array
    {
        $recurring = (bool) ($item['recurring'] ?? false);
        $sell = $recurring && ! empty($item['recurring_price']) ? $item['recurring_price'] : ($item['price'] ?? null);
        $cost = $recurring && ! empty($item['recurring_cost']) ? $item['recurring_cost'] : ($item['cost'] ?? null);

        return [
            'sell' => $sell !== null ? number_format((float) $sell, 2, '.', '') : null,
            'cost' => $cost !== null ? number_format((float) $cost, 2, '.', '') : null,
        ];
    }

    /** Attributes to store on a plan linked to $item (prices only when Halo gave a number). */
    public static function attributesFor(array $item): array
    {
        $p = self::pricesFor($item);
        $attrs = [
            'halo_item_id' => $item['id'],
            'halo_item_name' => mb_substr($item['name'], 0, 255),
            'halo_item_code' => $item['code'] !== '' ? mb_substr($item['code'], 0, 100) : null,
            'halo_prices_synced_at' => now(),
        ];
        if ($p['sell'] !== null) {
            $attrs['sell_price'] = $p['sell'];
        }
        if ($p['cost'] !== null) {
            $attrs['cost_price'] = $p['cost'];
        }

        return $attrs;
    }

    /**
     * Refresh the prices of linked plans from Halo (one lookup per distinct item).
     *
     * @param  Collection<int,VocusPlan>  $plans
     * @return array{updated:int,unchanged:int,missing:int,changes:array<string,array>}
     */
    public function refresh(Collection $plans): array
    {
        $out = ['updated' => 0, 'unchanged' => 0, 'missing' => 0, 'changes' => []];
        $items = [];
        foreach ($plans->filter(fn ($p) => $p->halo_item_id) as $plan) {
            $id = (int) $plan->halo_item_id;
            if (! array_key_exists($id, $items)) {
                $items[$id] = $this->resolve($id, $plan->halo_item_name);
            }
            $item = $items[$id];
            if (! $item) {
                $out['missing']++;

                continue;
            }
            $old = ['cost_price' => (string) $plan->cost_price, 'sell_price' => (string) $plan->sell_price];
            $plan->update(self::attributesFor($item));
            $new = ['cost_price' => (string) $plan->cost_price, 'sell_price' => (string) $plan->sell_price];
            if ($old !== $new) {
                $out['updated']++;
                $out['changes'][$plan->plan_id] = ['old' => $old, 'new' => $new];
            } else {
                $out['unchanged']++;
            }
        }

        return $out;
    }
}
