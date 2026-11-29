<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    public function test_pages_may_only_be_framed_by_infravo_itself(): void
    {
        $this->get('/infravo/login')->assertOk()
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_https_requests_pin_the_browser_to_https(): void
    {
        $this->get('https://localhost/infravo/login')->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
