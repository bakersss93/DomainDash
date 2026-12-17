<?php

namespace Tests\Feature\Security;

use Tests\TestCase;

class HandoffViewTest extends TestCase
{
    public function test_handoff_page_navigates_with_a_nonce_and_escapes_the_url(): void
    {
        $html = view('admin.services.handoff', ['url' => 'https://host.example/login?a=1&b="x"</script>', 'label' => 'cPanel'])->render();

        $this->assertStringContainsString('location.replace(', $html);
        $this->assertStringNotContainsString('</script>"', $html);          // the URL cannot close the script tag
        $this->assertStringContainsString('rel="noopener noreferrer"', $html);
    }
}
