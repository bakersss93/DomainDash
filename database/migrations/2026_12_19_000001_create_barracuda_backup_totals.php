<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Cloud-to-cloud backup totals per platform ("Backups by source") for 7, 30 and 90 day windows. */
    public function up(): void
    {
        if (! Schema::hasTable('barracuda_backup_totals')) {
            $this->createTable();
        }
        // Separate, guarded step: MySQL DDL is not transactional, so a crash after CREATE must not leave the table without its unique.
        if (! Schema::hasIndex('barracuda_backup_totals', ['barracuda_account_id', 'range'], 'unique')) {
            Schema::table('barracuda_backup_totals', fn (Blueprint $t) => $t->unique(['barracuda_account_id', 'range']));
        }
    }

    private function createTable(): void
    {
        Schema::create('barracuda_backup_totals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('barracuda_account_id')->constrained()->cascadeOnDelete();
            $t->string('range', 20);                       // LAST_7_DAYS | LAST_30_DAYS | LAST_90_DAYS
            $t->json('sources')->nullable();                // source => count
            $t->unsignedBigInteger('data_size')->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barracuda_backup_totals');
    }
};
