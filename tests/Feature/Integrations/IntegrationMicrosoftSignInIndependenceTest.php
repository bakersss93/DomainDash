<?php

namespace Tests\Feature\Integrations;

use App\Support\Integrations\Integrations;
use Tests\Feature\Microsoft\MicrosoftTestCase;

/** Client Microsoft sign-in has its own switch (Single sign-on); the Microsoft Partner switch must not affect it. */
class IntegrationMicrosoftSignInIndependenceTest extends MicrosoftTestCase
{
    public function test_client_microsoft_sign_in_still_works_with_microsoft_partner_disabled(): void
    {
        Integrations::set('microsoft_partner', false);
        $user = $this->customer('amy@acme.com');

        $flow = $this->begin();
        $this->fakeMicrosoft($this->idToken($this->claims($flow)));
        $this->oidcCallback($flow)->assertRedirect(config('fortify.home', '/dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertFalse(Integrations::enabled('microsoft_partner'));
    }

    public function test_microsoft_partner_switch_does_not_touch_the_sign_in_setting_and_the_other_way_round(): void
    {
        $before = \App\Models\Setting::get(\App\Services\Microsoft\MicrosoftSettings::KEY);
        Integrations::set('microsoft_partner', false);
        $this->assertSame($before, \App\Models\Setting::get(\App\Services\Microsoft\MicrosoftSettings::KEY));
        $this->assertTrue(\App\Services\Microsoft\MicrosoftSettings::enabled());

        Integrations::set('microsoft_partner', true);
        \App\Models\Setting::put(\App\Services\Microsoft\MicrosoftSettings::KEY, array_merge((array) $before, ['enabled' => false]));
        $this->assertTrue(Integrations::enabled('microsoft_partner'));
        $this->assertFalse(\App\Services\Microsoft\MicrosoftSettings::enabled());
    }
}
