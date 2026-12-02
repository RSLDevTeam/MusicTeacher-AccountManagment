<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TwoFactorChallengeTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_two_factor_login_is_unavailable(): void
    {
        $this->get('/two-factor-challenge')->assertNotFound();
        $this->post('/two-factor-challenge', ['code' => '123456'])->assertNotFound();

        $this->assertGuest();
    }

    public function test_local_passkey_login_is_unavailable(): void
    {
        $this->get('/passkeys/login/options')->assertNotFound();
        $this->post('/passkeys/login', [])->assertNotFound();

        $this->assertGuest();
    }
}
