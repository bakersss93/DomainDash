<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Staff-only "Last sign-in attempts" for each SAML connection (last 20 are kept, older rows are pruned on insert).
 * Holds what Entra sent about the person (UPN, NameID, tenant, group object IDs) and the outcome. Never the raw
 * assertion or its signature.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saml_login_diagnostics', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saml_connection_id')->constrained('saml_connections')->cascadeOnDelete();
            $table->timestamp('occurred_at')->index();
            $table->string('outcome', 12); // success | failure
            $table->string('reason', 64);
            $table->string('email')->nullable();
            $table->string('name_id')->nullable();
            $table->string('tenant_id', 64)->nullable();
            $table->boolean('groups_claim_present')->default(false);
            $table->string('groups_claim_source', 16)->nullable(); // groups | role
            $table->json('groups')->nullable();        // values received, as sent (capped)
            $table->boolean('groups_look_like_names')->default(false);
            $table->boolean('groups_overage')->default(false);
            $table->json('roles')->nullable();         // roles resolved from the groups
            $table->timestamps();

            $table->index(['saml_connection_id', 'occurred_at']);
        });

        Schema::table('saml_connections', function (Blueprint $table) {
            $table->boolean('force_authn')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('saml_connections', function (Blueprint $table) {
            $table->dropColumn('force_authn');
        });
        Schema::dropIfExists('saml_login_diagnostics');
    }
};
