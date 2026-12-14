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
        $keep = DB::table('barracuda_products')->selectRaw('MAX(id) as id')->groupBy('barracuda_account_id', 'product');
        DB::table('barracuda_products')->whereNotIn('id', $keep->pluck('id'))->delete();

        Schema::table('barracuda_products', function (Blueprint $t) {
            $t->dropIndex(['barracuda_account_id', 'product']);
            $t->unique(['barracuda_account_id', 'product']);
        });
    }

    public function down(): void
    {
        Schema::table('barracuda_products', function (Blueprint $t) {
            $t->dropUnique(['barracuda_account_id', 'product']);
            $t->index(['barracuda_account_id', 'product']);
        });
    }
};
