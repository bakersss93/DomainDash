<?php

namespace App\Services\Barracuda;

use App\Models\BarracudaProductType;
use App\Services\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The product catalogue (table barracuda_product_types) as the single source of product names, switches and hints.
 * config/barracuda.php only supplies the defaults the table was seeded with. A code with no row is treated as an
 * enabled product named after its code, so nothing breaks before the sync has recorded it.
 * Bound as a scoped singleton (one read per request / queued job); saving or deleting a row forgets it.
 */
class BarracudaProductTypes
{
    /** @var Collection<string,BarracudaProductType>|null */
    private ?Collection $rows = null;

    public function forget(): void
    {
        $this->rows = null;
    }

    /** @return Collection<string,BarracudaProductType> keyed by code */
    public function all(): Collection
    {
        if ($this->rows === null) {
            $this->rows = Schema::hasTable('barracuda_product_types')
                ? BarracudaProductType::query()->orderBy('sort_order')->orderBy('code')->get()->keyBy('code')
                : collect();
        }

        return $this->rows;
    }

    public function find(string $code): ?BarracudaProductType
    {
        return $this->all()->get($code);
    }

    public function name(string $code): string
    {
        $name = trim((string) $this->find($code)?->name);

        return $name !== '' ? $name : (string) (config('barracuda.products.'.$code)[0] ?? $code);
    }

    public function enabled(string $code): bool
    {
        return $this->find($code)?->enabled ?? true;
    }

    /** @return list<string> */
    public function disabledCodes(): array
    {
        return $this->all()->where('enabled', false)->keys()->map(fn ($c) => (string) $c)->values()->all();
    }

    public function hint(string $code): string
    {
        return trim((string) $this->find($code)?->billing_hint);
    }

    /** Category label for display: the table's own category, else the one the API reported. */
    public function categoryLabel(string $code, ?string $apiCategory): ?string
    {
        $own = trim((string) $this->find($code)?->category);
        $raw = $own !== '' ? $own : $apiCategory;

        return $raw ? (string) (config('barracuda.categories.'.$raw) ?? $raw) : null;
    }

    /**
     * Called by the sync for every product code the API returns. An unknown code gets a row (enabled, named after its
     * code, flagged New) so nothing silently disappears; known codes are left alone. Returns the new row or null.
     */
    public function discover(string $code, ?string $apiCategory): ?BarracudaProductType
    {
        if ($code === '' || $this->find($code) !== null || ! Schema::hasTable('barracuda_product_types')) {
            return null;
        }

        try {
            $row = BarracudaProductType::query()->create([
                'code' => $code, 'name' => $code, 'category' => $apiCategory, 'enabled' => true,
                'sort_order' => 1000, 'source' => BarracudaProductType::DISCOVERED, 'reviewed_at' => null,
            ]);
        } catch (QueryException) {
            $this->forget();      // created meanwhile by another run: nothing to do

            return null;
        }

        AuditLogger::logSystem('barracuda.product_type.discovered', "New Barracuda product code {$code} found by the sync.", ['function' => 'barracuda-sync', 'automated' => true], [
            'new_values' => ['code' => $code, 'category' => $apiCategory],
        ]);

        return $row;
    }
}
