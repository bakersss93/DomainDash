<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Re-authentication policy. `users.sso_authenticated_at` is the last time Microsoft itself authenticated the person
 * (the assertion's AuthnInstant / the ID token's auth_time), not the time DomainDash accepted the sign-in. The
 * diagnostics table also keeps the AuthnInstant of each attempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('sso_authenticated_at')->nullable();
        });

        Schema::table('saml_login_diagnostics', function (Blueprint $table) {
            $table->timestamp('authn_instant')->nullable();
        });

        // Best available history for people who signed in before this column existed.
        DB::table('users')->whereNotNull('saml_last_login_at')->update(['sso_authenticated_at' => DB::raw('saml_last_login_at')]);
        DB::table('users')->whereNull('sso_authenticated_at')->whereNotNull('microsoft_last_login_at')
            ->update(['sso_authenticated_at' => DB::raw('microsoft_last_login_at')]);
    }

    public function down(): void
    {
        Schema::table('saml_login_diagnostics', function (Blueprint $table) {
            $table->dropColumn('authn_instant');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('sso_authenticated_at');
        });
    }
};
