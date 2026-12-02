<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_password_reset_screens_are_unavailable(): void
    {
        $this->get('/forgot-password')->assertNotFound();
        $this->get('/reset-password/token')->assertNotFound();
    }

    public function test_local_password_reset_emails_cannot_be_requested(): void
    {
        $user = User::factory()->create();
        Notification::fake();

        $this->post('/forgot-password', ['email' => $user->email])->assertNotFound();

        Notification::assertNothingSent();
    }

    public function test_passwords_cannot_be_reset_locally(): void
    {
        $user = User::factory()->create();
        $password = $user->password;

        $this->post('/reset-password', [
            'token' => 'token',
            'email' => $user->email,
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertNotFound();

        $this->assertSame($password, $user->fresh()->password);
        $this->assertGuest();
    }
}
