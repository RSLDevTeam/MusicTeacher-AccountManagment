<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_security_settings_do_not_require_a_local_password(): void
    {
        $this->withConfirmedCognitoSetup();

        $this->actingAsCognito(User::factory()->create())
            ->get(route('security.edit'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('settings/security')
                ->missing('passwordRules')
                ->missing('canManagePasskeys')
                ->missing('canManageTwoFactor'));
    }

    public function test_guests_must_sign_in_to_view_security_settings(): void
    {
        $this->get(route('security.edit'))->assertRedirect(route('login'));
    }

    public function test_local_password_updates_are_unavailable(): void
    {
        $user = User::factory()->create();
        $password = $user->password;

        $this->actingAsCognito($user)->put('/settings/password', [
            'current_password' => 'password',
            'password' => 'new-password',
            'password_confirmation' => 'new-password',
        ])->assertNotFound();

        $this->assertSame($password, $user->fresh()->password);
    }
}
