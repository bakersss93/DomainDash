<?php

use App\Models\Setting;
use App\Support\Integrations\Integrations;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Per-integration Enable switch (Settings > each integration). Before this release an integration was "on" simply
 * because it was configured, so the deploy turns each one on when it is configured (the same checks the Settings
 * tiles used: HaloPSA URL + client ID, IT Glue / Synergy / IP2WHOIS API key, Vocus access key, Microsoft Partner
 * tenant + client ID + secret, Backups host) and off otherwise. Nothing that is in use today disappears.
 *
 * Idempotent: an `integrations` setting that already exists (an Administrator has been using the switches) is never
 * overwritten. down() is a no-op: the flags are plain settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('settings')) {
            return;
        }

        if (Setting::query()->where('key', Integrations::SETTING_KEY)->exists()) {
            return;
        }

        Integrations::replace(Integrations::backfillFlags());
    }

    public function down(): void
    {
        //
    }
};
