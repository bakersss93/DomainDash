<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Editable Barracuda product catalogue (Settings > Barracuda > Products).
 *
 * Seeds one enabled row per code in the config defaults (config/barracuda.php 'products', now only the seed) and moves
 * the per-product HaloPSA line-description hints out of the `barracuda_billing` setting into the new rows.
 * Idempotent: existing rows (and hints already moved) are never overwritten; the hints are removed from the setting
 * only after they were copied. down() drops the table; the moved hints are not restored (they were plain text).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('barracuda_product_types')) {
            Schema::create('barracuda_product_types', function (Blueprint $t) {
                $t->id();
                $t->string('code', 60)->unique();         // exactly as the API returns it (productName)
                $t->string('name', 120);
                $t->string('category', 60)->nullable();   // null: use the productCategory the API reports
                $t->boolean('enabled')->default(true);
                $t->string('billing_hint', 120)->nullable();
                $t->string('notes', 500)->nullable();
                $t->unsignedInteger('sort_order')->default(0);
                $t->string('source', 20)->default('manual'); // seeded | discovered | manual
                $t->timestamp('reviewed_at')->nullable();    // discovered rows: null until an administrator saved them
                $t->timestamps();
            });
        }

        $now = now();
        $i = 0;
        foreach ((array) config('barracuda.products', []) as $code => $def) {
            $i++;
            $name = is_array($def) ? (string) ($def[0] ?? $code) : (string) $def;
            DB::table('barracuda_product_types')->insertOrIgnore([
                'code' => (string) $code, 'name' => $name, 'category' => null, 'enabled' => true, 'billing_hint' => null,
                'notes' => null, 'sort_order' => $i * 10, 'source' => 'seeded', 'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $this->moveHints($now);
    }

    private function moveHints($now): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }
        $settings = Setting::query()->where('key', 'barracuda_billing')->first();
        $value = $settings ? (array) $settings->value : [];
        $hints = (array) ($value['hints'] ?? []);
        if ($hints === []) {
            return;
        }

        foreach ($hints as $code => $hint) {
            $code = (string) $code;
            $hint = mb_substr(trim((string) $hint), 0, 120);
            if ($hint === '' || ! preg_match('/^[A-Za-z0-9_]{1,60}$/', $code)) {
                continue;
            }
            DB::table('barracuda_product_types')->insertOrIgnore([
                'code' => $code, 'name' => $code, 'enabled' => true, 'sort_order' => 1000, 'source' => 'manual',
                'reviewed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('barracuda_product_types')->where('code', $code)->whereNull('billing_hint')->update(['billing_hint' => $hint]);
        }

        unset($value['hints']);
        Setting::put('barracuda_billing', $value);
    }

    public function down(): void
    {
        Schema::dropIfExists('barracuda_product_types');
    }
};
