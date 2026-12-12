<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vocus_plans', function (Blueprint $table) {
            $table->string('halo_item_code', 100)->nullable()->after('halo_item_name');
            $table->timestamp('halo_prices_synced_at')->nullable()->after('halo_item_code');
        });
    }

    public function down(): void
    {
        Schema::table('vocus_plans', function (Blueprint $table) {
            $table->dropColumn(['halo_item_code', 'halo_prices_synced_at']);
        });
    }
};
