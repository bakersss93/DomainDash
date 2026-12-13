<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Microsoft 365 licensing snapshots (one row set per client tenant, replaced on every sync), the per-client sync /
 * consent state, and the links from a subscription to a HaloPSA recurring invoice line (staff billing comparison).
 * Idempotent: each table is only created when it is missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('m365_subscriptions')) {
            Schema::create('m365_subscriptions', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->constrained()->cascadeOnDelete();
                $t->uuid('tenant_id');
                $t->uuid('sku_id');
                $t->string('sku_part_number', 120);
                $t->string('friendly_name', 255)->nullable();
                $t->string('applies_to', 20)->nullable();
                $t->string('capability_status', 30)->nullable();
                $t->unsignedInteger('prepaid_enabled')->default(0);
                $t->unsignedInteger('prepaid_suspended')->default(0);
                $t->unsignedInteger('prepaid_warning')->default(0);
                $t->unsignedInteger('consumed_units')->default(0);
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique(['client_id', 'sku_id']);
                $t->index('tenant_id');
            });
        }

        if (! Schema::hasTable('m365_user_licenses')) {
            Schema::create('m365_user_licenses', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->constrained()->cascadeOnDelete();
                $t->uuid('tenant_id');
                $t->uuid('user_object_id');
                $t->string('display_name', 255)->nullable();
                $t->string('user_principal_name', 255)->nullable();
                $t->boolean('account_enabled')->default(true);
                $t->json('sku_ids');
                $t->timestamp('synced_at')->nullable();
                $t->timestamps();
                $t->unique(['client_id', 'user_object_id']);
                $t->index('tenant_id');
            });
        }

        if (! Schema::hasTable('m365_tenant_states')) {
            Schema::create('m365_tenant_states', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->unique()->constrained()->cascadeOnDelete();
                $t->uuid('tenant_id');
                // unknown | granted | missing  (missing = Microsoft answered a consent error, AADSTS65001 and friends)
                $t->string('consent_status', 20)->default('unknown');
                $t->timestamp('consent_checked_at')->nullable();
                $t->timestamp('consent_granted_at')->nullable();
                $t->string('last_error_reason', 40)->nullable();
                $t->string('last_error', 500)->nullable();
                $t->unsignedInteger('retry_after')->nullable();
                $t->timestamp('last_attempt_at')->nullable();
                $t->timestamp('last_success_at')->nullable();
                $t->timestamps();
            });
        }

        if (! Schema::hasTable('m365_billing_links')) {
            Schema::create('m365_billing_links', function (Blueprint $t) {
                $t->id();
                $t->foreignId('client_id')->constrained()->cascadeOnDelete();
                $t->uuid('sku_id');
                $t->unsignedBigInteger('halo_recurring_invoice_id');
                $t->string('halo_recurring_invoice_name', 255)->nullable();
                $t->unsignedBigInteger('halo_line_id');
                $t->string('halo_line_label', 255)->nullable();
                $t->integer('billed_quantity')->nullable();
                $t->timestamp('billed_synced_at')->nullable();
                $t->string('billing_error', 500)->nullable();
                $t->timestamp('last_pushed_at')->nullable();
                $t->timestamps();
                $t->unique(['client_id', 'sku_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('m365_billing_links');
        Schema::dropIfExists('m365_tenant_states');
        Schema::dropIfExists('m365_user_licenses');
        Schema::dropIfExists('m365_subscriptions');
    }
};
