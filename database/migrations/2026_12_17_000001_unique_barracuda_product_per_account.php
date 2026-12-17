<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** One row per product per account, so the sync can upsert instead of delete + insert. */
    public function up(): void
    {
        // Collapse any existing duplicates (keep the newest row) before the index goes on.
        // Rows that have a newer twin (same account + product, higher id), deleted in chunks. A self-join keeps this
        // clear of MySQL error 1093 and of the placeholder limit a huge whereNotIn() list would hit.
        $dupes = DB::table('barracuda_products as p')
            ->join('barracuda_products as n', function ($j) {
                $j->on('n.barracuda_account_id', '=', 'p.barracuda_account_id')
                    ->on('n.product', '=', 'p.product')
                    ->whereColumn('n.id', '>', 'p.id');
            })
            ->distinct()->pluck('p.id');
        foreach ($dupes->chunk(1000) as $ids) {
            DB::table('barracuda_products')->whereIn('id', $ids->all())->delete();
        }

        // Add the unique index first: on MySQL the foreign key on barracuda_account_id needs an index that starts with
        // that column, so the old plain index can only be dropped once the unique one exists.
        if (! Schema::hasIndex('barracuda_products', ['barracuda_account_id', 'product'], 'unique')) {
            Schema::table('barracuda_products', fn (Blueprint $t) => $t->unique(['barracuda_account_id', 'product']));
        }
        if (Schema::hasIndex('barracuda_products', 'barracuda_products_barracuda_account_id_product_index')) {
            Schema::table('barracuda_products', fn (Blueprint $t) => $t->dropIndex('barracuda_products_barracuda_account_id_product_index'));
        }
    }

    public function down(): void
    {
        Schema::table('barracuda_products', function (Blueprint $t) {
            $t->index(['barracuda_account_id', 'product']);   // before dropping the unique, so the foreign key keeps an index
        });
        Schema::table('barracuda_products', function (Blueprint $t) {
            $t->dropUnique(['barracuda_account_id', 'product']);
        });
    }
};
