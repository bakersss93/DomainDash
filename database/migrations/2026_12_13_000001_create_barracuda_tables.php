<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // BarracudaONE child accounts of the MSP's partner credential. The mapping to a DomainDash client is
        // barracuda_accounts.client_id: one account to one client (unique; several unmapped rows are fine).
        if (! Schema::hasTable('barracuda_accounts')) {
            Schema::create('barracuda_accounts', function (Blueprint $t) {
                $t->id();
                $t->string('account_id', 20)->unique();
                $t->string('name')->nullable();
                $t->foreignId('client_id')->nullable()->unique()->constrained()->nullOnDelete();
                $t->boolean('listed')->default(true);            // false: dropped out of the last child-account list
                $t->timestamp('last_attempt_at')->nullable();
                $t->timestamp('last_success_at')->nullable();
                $t->string('last_error_reason', 40)->nullable();
                $t->string('last_error', 500)->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('barracuda_products')) {
            Schema::create('barracuda_products', function (Blueprint $t) {
                $t->id();
                $t->foreignId('barracuda_account_id')->constrained()->cascadeOnDelete();
                $t->string('product', 40);
                $t->string('category', 40)->nullable();
                $t->string('state', 40);
                $t->boolean('is_trial')->default(false);
                $t->string('serial', 100)->nullable();
                $t->timestamp('last_updated')->nullable();
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->index(['barracuda_account_id', 'product']);
            });
        }

        if (! Schema::hasTable('barracuda_alerts')) {
            Schema::create('barracuda_alerts', function (Blueprint $t) {
                $t->id();
                $t->foreignId('barracuda_account_id')->constrained()->cascadeOnDelete();
                $t->timestamp('alert_time')->nullable();
                $t->string('type', 40)->nullable();
                $t->string('severity', 40);
                $t->string('category', 60)->nullable();
                $t->string('status', 100)->nullable();
                $t->string('description', 1000)->nullable();
                $t->string('source', 200)->nullable();
                $t->string('link', 2000)->nullable();            // only ever an https *.barracudanetworks.com URL
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->index(['barracuda_account_id', 'severity']);
            });
        }

        if (! Schema::hasTable('barracuda_reports')) {
            Schema::create('barracuda_reports', function (Blueprint $t) {
                $t->id();
                $t->foreignId('barracuda_account_id')->constrained()->cascadeOnDelete();
                $t->string('report', 40);                        // ValueReport | AiRiskReport
                $t->string('date_range', 40);
                $t->string('title', 200)->nullable();
                $t->json('widgets')->nullable();
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique(['barracuda_account_id', 'report']);
            });
        }

        // Optional Email Gateway Defense API accounts (beta). client_id is an own mapping; when it is empty the client
        // of the BarracudaONE account with the same account ID is used.
        if (! Schema::hasTable('barracuda_egd_accounts')) {
            Schema::create('barracuda_egd_accounts', function (Blueprint $t) {
                $t->id();
                $t->string('account_id', 20)->unique();
                $t->string('name')->nullable();
                $t->string('region', 20)->nullable();
                $t->string('status', 40)->nullable();
                $t->foreignId('client_id')->nullable()->unique()->constrained()->nullOnDelete();
                $t->boolean('listed')->default(true);
                $t->json('domains')->nullable();
                $t->json('statistics')->nullable();             // reduced totals, see EgdStatistics
                $t->timestamp('last_attempt_at')->nullable();
                $t->timestamp('last_success_at')->nullable();
                $t->string('last_error', 500)->nullable();
                $t->timestamps();
            });
        }

        // Staff only: a client's Barracuda product linked to one HaloPSA recurring invoice line.
        if (! Schema::hasTable('barracuda_billing_links')) {
            Schema::create('barracuda_billing_links', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->constrained()->cascadeOnDelete();
                $t->string('product', 40);
                $t->unsignedBigInteger('halo_recurring_invoice_id');
                $t->string('halo_recurring_invoice_name')->nullable();
                $t->unsignedBigInteger('halo_line_id');
                $t->string('halo_line_label')->nullable();
                $t->boolean('line_inactive')->default(false);
                $t->integer('billed_quantity')->nullable();
                $t->timestamp('billed_synced_at')->nullable();
                $t->string('billing_error', 500)->nullable();
                $t->timestamp('last_pushed_at')->nullable();
                $t->timestamps();
                $t->unique(['client_id', 'product']);
            });
        }

        // History of the customer request buttons (what was asked, by whom, the Halo ticket). Pasted email headers and
        // other free text live only in the ticket, never here.
        if (! Schema::hasTable('barracuda_requests')) {
            Schema::create('barracuda_requests', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->constrained()->cascadeOnDelete();
                $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $t->string('type', 40);                          // release | report-suspicious | allowblock | policy
                $t->string('summary', 255);
                $t->string('halo_ticket_id', 40)->nullable();
                $t->timestamps();
                $t->index(['client_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        foreach (['barracuda_requests', 'barracuda_billing_links', 'barracuda_egd_accounts', 'barracuda_reports', 'barracuda_alerts', 'barracuda_products', 'barracuda_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
