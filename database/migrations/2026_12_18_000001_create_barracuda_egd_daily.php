<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Daily email totals kept by us, because the Email Gateway Defense API only returns the last 30 days. */
    public function up(): void
    {
        if (! Schema::hasTable('barracuda_egd_daily')) {
            $this->createTable();
        }
        // MySQL limits identifiers to 64 characters, so the unique index gets an explicit short name. This also repairs a
        // first attempt that created the table but failed on the generated (too long) index name.
        if (! Schema::hasIndex('barracuda_egd_daily', self::UNIQUE)) {
            Schema::table('barracuda_egd_daily', fn (Blueprint $t) => $t->unique(['barracuda_egd_account_id', 'day', 'direction'], self::UNIQUE));
        }
    }

    private const UNIQUE = 'bq_egd_daily_acct_day_dir_unique';

    private function createTable(): void
    {
        Schema::create('barracuda_egd_daily', function (Blueprint $t) {
            $t->id();
            $t->foreignId('barracuda_egd_account_id')->constrained()->cascadeOnDelete();
            $t->date('day');
            $t->string('direction', 8);            // inbound | outbound
            $t->json('actions');                    // allowed/blocked/quarantined/deferred => count
            $t->json('threats')->nullable();        // threat => count (blocked + quarantined)
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('barracuda_egd_daily');
    }
};
