<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Session timeouts. `users.remember_issued_at` is when the person's current "Keep me logged in" cookie was issued.
 * Laravel's recaller cookie carries no timestamp, so the server enforces the maximum remember duration from this
 * column (see App\Services\Auth\SessionPolicy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('remember_issued_at')->nullable();
        });

        // Cookies issued before this column existed got Laravel's ~5 year lifetime. Give every user who may hold one the
        // configured window from now (instead of refusing them all at once); after that the maximum duration applies.
        DB::table('users')->whereNotNull('remember_token')->update(['remember_issued_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('remember_issued_at');
        });
    }
};
