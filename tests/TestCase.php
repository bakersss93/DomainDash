<?php

namespace Tests;

use App\Models\Setting;
use App\Support\Integrations\Integrations;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Schema;

abstract class TestCase extends BaseTestCase
{
    /**
     * Integrations are off until an Administrator enables them. Most tests exercise the integrated product, so every
     * test starts with all of them enabled (inside the test's database transaction); tests of the switch itself call
     * Integrations::replace() / Integrations::set() to turn individual ones off.
     */
    protected bool $enableIntegrations = true;

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->enableIntegrations) {
            try {
                if (Schema::hasTable('settings')) {
                    Integrations::replace(array_fill_keys(Integrations::keys(), true));
                }
            } catch (\Throwable) {
                // tests without a database
            }
        }
    }
}
